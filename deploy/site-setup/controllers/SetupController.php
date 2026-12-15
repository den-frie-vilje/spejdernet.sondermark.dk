<?php

namespace denfrievilje\modules\sitesetup\controllers;

use humhub\libs\BasePermission;
use humhub\modules\content\components\ContentContainerModule;
use humhub\modules\content\components\ContentContainerModuleManager;
use humhub\modules\content\models\Content;
use humhub\modules\space\models\Space;
use humhub\modules\user\components\PermissionManager;
use humhub\modules\user\models\Group;
use Yii;
use yii\db\Query;
use yii\helpers\Url;
use yii\web\Controller;
use yii\web\Response;

/**
 * How the site is set up, for an assistant that helps the people who
 * administer it to understand why a space behaves as it does and what to
 * change: who sees it, what each role may do there and why, which modules
 * run there and why, and the page on which each thing is changed.
 *
 *   GET /api/v1/site-setup              the site, and every space and group in brief
 *   GET /api/v1/site-setup/space/<id>   one space in full
 *   GET /api/v1/site-setup/group/<id>   one group in full
 *
 * Every state is the answer of HumHub's own code (the permission manager,
 * the space's module manager, the space's advanced settings), read and never
 * written, so it is the state the site acts on. Beside it stands where the
 * state comes from, which the same code reads from the tables named here.
 *
 * The answers hold configuration. They hold no content, no member and no
 * member id, and no free text beyond the names administrators gave spaces,
 * groups, pages and profile fields; members are counted.
 *
 * The caller is not a HumHub user. It presents the token whose SHA-256 the
 * module's tokenHash setting holds (deploy/entrypoint.d/40-site-setup.sh
 * writes it from SITE_SETUP_TOKEN), so the token opens these addresses and
 * nothing else on the site. Without a stored hash every request is refused.
 *
 * This is a deliberate step off HumHub's pattern for a module's API, which
 * is the restApiAddRules event and a controller extending the REST module's
 * BaseController (rest/docs/DEVELOPER.md). That pattern signs a HumHub user
 * in (rest/components/User.php, loginByAccessToken), so its token is an
 * account that reaches every other REST address with the account's rights.
 * These answers go to an assistant that must read nothing but the setup
 * (the board's decision, Ole 2026-12-15), so the caller is no account.
 */
class SetupController extends Controller
{
    public $enableCsrfValidation = false;

    private const VISIBILITY = [
        0 => 'private: only members see the space',
        1 => 'registered users: every signed-in person sees the space',
        2 => 'public: visitors who are not signed in see the space too',
    ];
    private const JOIN_POLICY = [
        0 => 'invitation only',
        1 => 'invitation, or an application an administrator of the space approves',
        2 => 'free: every signed-in person can join',
    ];
    private const SPACE_STATUS = [0 => 'disabled', 1 => 'enabled', 2 => 'archived'];
    private const USER_STATUS = [0 => 'deactivated', 1 => 'enabled', 2 => 'awaiting approval', 3 => 'soft deleted'];
    private const MEMBERSHIP_STATUS = [1 => 'invited', 2 => 'applicants', 3 => 'members'];
    private const MODULE_DEFAULT = [
        0 => 'off until an administrator of the space turns it on',
        1 => 'on in a new space; an administrator of the space can turn it off',
        2 => 'on in every space; it cannot be turned off in a space',
        3 => 'not offered to spaces',
    ];

    // A setting's value is answered when it is a whole number of at most six
    // digits, a boolean or empty, which covers switches, limits and ids. A
    // text value is answered only for the names listed here; every other
    // setting is named with whether it is set, since a text value can be a
    // key, an address or prose.
    private const TEXT_SETTINGS = ['base' => ['name', 'baseUrl', 'defaultLanguage', 'defaultTimeZone']];
    private const NEVER_A_VALUE = '/secret|passw|key|token|salt|hash|dsn|licen[cs]e|credential/i';

    private const HOW_TO_READ = 'Whether a person can see or do a thing in a space is decided in this order. '
        . '1. access: the visibility of the space decides who sees it at all, the join policy who becomes a member. '
        . '2. The role the person acts in: a member is owner, admin, moderator or member; a signed-in person who is '
        . 'not a member acts as user, and a visitor as guest where guests are let in. Following a space is not '
        . 'membership: a follower gets the public content on the dashboard and no access to the private. A person '
        . 'who is invited or has applied is no member until the invitation is accepted or the application approved. '
        . '3. content: a piece of content is private (members only) or public (everyone who sees the space); the '
        . 'space sets what new content starts as. '
        . '4. modules: a function exists in the space only when its module is on there. '
        . '5. permissions: for each role, allow or deny, with "because" saying where the state comes from. A state '
        . 'set in the space wins over the default for every space, which wins over the module\'s built-in default. '
        . 'A member of an administrative group passes every check everywhere, and the author of a piece of content '
        . 'may edit and delete it whatever the role. where_to_change names the page on which each thing is changed: '
        . 'a space\'s pages are open to its owner and administrators, the administration pages to system '
        . 'administrators. shown_as, title and description are the words the site\'s own pages use.';

    public function beforeAction($action)
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $hash = (string) $this->module->settings->get('tokenHash');
        $header = (string) Yii::$app->request->headers->get('Authorization');
        if ($hash === '' || !preg_match('/^Bearer\s+(\S+)$/', $header, $match)
            || !hash_equals($hash, hash('sha256', $match[1]))) {
            // Answered here, not thrown: HumHub's error page sends a guest
            // who is refused to the sign-in form (controllers/ErrorController.php).
            return $this->refuse(403, 'The site setup needs its token.');
        }

        return parent::beforeAction($action);
    }

    public function actionIndex()
    {
        $memberCounts = array_column(
            (new Query())->select(['space_id', 'n' => 'COUNT(*)'])->from('space_membership')
                ->where(['status' => 3])->groupBy('space_id')->all(),
            'n',
            'space_id',
        );
        $spaces = [];
        foreach ((new Query())->select(['id', 'name', 'visibility', 'join_policy', 'status'])
            ->from('space')->orderBy('name')->all() as $row) {
            $spaces[] = [
                'id' => (int) $row['id'],
                'name' => $row['name'],
                'visibility' => self::choice(Space::visibilityOptions(), self::VISIBILITY, $row['visibility']),
                'join_policy' => self::choice(Space::joinPolicyOptions(), self::JOIN_POLICY, $row['join_policy']),
                'status' => self::label(self::SPACE_STATUS, $row['status']),
                'members' => (int) ($memberCounts[$row['id']] ?? 0),
                'in_full' => Url::to(['/site-setup/setup/space', 'id' => $row['id']], true),
            ];
        }

        $groupCounts = array_column(
            (new Query())->select(['group_id', 'n' => 'COUNT(*)'])->from('group_user')->groupBy('group_id')->all(),
            'n',
            'group_id',
        );
        $groups = [];
        foreach ((new Query())->select(['id', 'name', 'is_admin_group', 'is_default_group'])
            ->from('{{group}}')->orderBy('name')->all() as $row) {
            $groups[] = [
                'id' => (int) $row['id'],
                'name' => $row['name'],
                'is_admin_group' => (bool) $row['is_admin_group'],
                'is_default_group' => (bool) $row['is_default_group'],
                'members' => (int) ($groupCounts[$row['id']] ?? 0),
                'in_full' => Url::to(['/site-setup/setup/group', 'id' => $row['id']], true),
            ];
        }

        // Members in summary: counts only, and a group of fewer than five in a
        // breakdown is answered as "under 5" so it points at nobody.
        $users = ['by_status' => [], 'languages' => [], 'registered_per_year' => []];
        foreach ((new Query())->select(['status', 'n' => 'COUNT(*)'])->from('user')->groupBy('status')->all() as $row) {
            $users['by_status'][self::label(self::USER_STATUS, $row['status'])] = (int) $row['n'];
        }
        $enabled = (new Query())->from('user')->where(['status' => 1]);
        foreach ((clone $enabled)->select(['language', 'n' => 'COUNT(*)'])->groupBy('language')->all() as $row) {
            $users['languages'][$row['language'] ?: 'site default'] = self::summary($row['n']);
        }
        foreach ((clone $enabled)->select(['y' => 'YEAR(created_at)', 'n' => 'COUNT(*)'])->groupBy('y')
            ->orderBy('y')->all() as $row) {
            $users['registered_per_year'][$row['y'] ?: 'unknown'] = self::summary($row['n']);
        }
        $users['enabled_users_signed_in'] = array_map(self::summary(...), (clone $enabled)->select([
            'last_7_days' => 'COALESCE(SUM(last_login >= NOW() - INTERVAL 7 DAY), 0)',
            'last_30_days' => 'COALESCE(SUM(last_login >= NOW() - INTERVAL 30 DAY), 0)',
            'last_90_days' => 'COALESCE(SUM(last_login >= NOW() - INTERVAL 90 DAY), 0)',
            'last_365_days' => 'COALESCE(SUM(last_login >= NOW() - INTERVAL 365 DAY), 0)',
            'never' => 'COALESCE(SUM(last_login IS NULL), 0)',
        ])->one());

        // Every installed module in its own words (module.json), and what it
        // does in a space nobody has touched.
        $enabledModules = array_column(
            (new Query())->select('module_id')->from('module_enabled')->all(),
            'module_id',
            'module_id',
        );
        $modules = [];
        foreach (Yii::$app->moduleManager->getModules() as $id => $module) {
            $configure = isset($enabledModules[$id]) ? $module->getConfigUrl() : '';
            $inSpaces = isset($enabledModules[$id]) && $module instanceof ContentContainerModule
                && $module->hasContentContainerType(Space::class);
            $modules[] = [
                'id' => $id,
                'version' => $module->getVersion(),
                'name' => $module->getName(),
                'description' => $module->getDescription(),
                'enabled' => isset($enabledModules[$id]),
            ] + ($inSpaces ? ['in_spaces' => self::label(
                self::MODULE_DEFAULT,
                ContentContainerModuleManager::getDefaultState(Space::class, $id),
            )] : []) + ($configure ? ['where_to_change' => Url::to($configure, true)] : []);
        }

        $categories = array_column(
            (new Query())->select(['id', 'title'])->from('profile_field_category')->all(),
            'title',
            'id',
        );
        $profileFields = [];
        foreach ((new Query())
            ->select(['internal_name', 'title', 'profile_field_category_id', 'field_type_class', 'required',
                'show_at_registration', 'editable', 'visible', 'searchable', 'sort_order'])
            ->from('profile_field')->orderBy(['profile_field_category_id' => SORT_ASC, 'sort_order' => SORT_ASC])
            ->all() as $row) {
            $profileFields[] = [
                'internal_name' => $row['internal_name'],
                'title' => $row['title'],
                'category' => $categories[$row['profile_field_category_id']] ?? null,
                'type' => self::shortName($row['field_type_class']),
                'required' => (bool) $row['required'],
                'show_at_registration' => (bool) $row['show_at_registration'],
                'editable' => (bool) $row['editable'],
                'visible' => (bool) $row['visible'],
                'searchable' => (bool) $row['searchable'],
            ];
        }

        $customPages = [];
        if (Yii::$app->db->schema->getTableSchema('custom_pages_page') !== null) {
            foreach ((new Query())
                ->select(['id', 'title', 'type', 'target', 'sort_order', 'visibility', 'in_new_window'])
                ->from('custom_pages_page')->orderBy('id')->all() as $row) {
                $customPages[] = [
                    'id' => (int) $row['id'],
                    'title' => $row['title'],
                    'type' => $row['type'],
                    'target' => $row['target'],
                    'sort_order' => self::number($row['sort_order']),
                    'visibility' => $row['visibility'],
                    'in_new_window' => (bool) $row['in_new_window'],
                ];
            }
        }

        return [
            'how_to_read' => self::HOW_TO_READ,
            'humhub_version' => Yii::$app->version,
            // The administration pages (admin/controllers), open to system
            // administrators; a space's own pages are listed with the space.
            'where_to_change' => [
                'modules_and_what_they_do_in_spaces' => Url::to(['/admin/module/list'], true),
                'groups' => Url::to(['/admin/group/index'], true),
                'users' => Url::to(['/admin/user/index'], true),
                'profile_fields' => Url::to(['/admin/user-profile/index'], true),
                'defaults_for_every_space' => Url::to(['/admin/space/settings'], true),
                'default_permissions_for_every_space' => Url::to(['/admin/space/permissions'], true),
                'sign_in_and_registration' => Url::to(['/admin/authentication/index'], true),
                'settings_general' => Url::to(['/admin/setting/basic'], true),
                'settings_appearance' => Url::to(['/admin/setting/design'], true),
                'settings_files' => Url::to(['/admin/setting/file'], true),
                'settings_mail' => Url::to(['/admin/setting/mailing-server'], true),
                'settings_advanced' => Url::to(['/admin/setting/advanced'], true),
            ],
            'spaces' => $spaces,
            'groups' => $groups,
            'modules' => $modules,
            'users' => $users,
            'profile_fields' => $profileFields,
            'custom_pages' => $customPages,
            'settings' => array_map(
                self::setting(...),
                (new Query())->select(['module_id', 'name', 'value'])->from('setting')
                    ->orderBy(['module_id' => SORT_ASC, 'name' => SORT_ASC])->all(),
            ),
        ];
    }

    public function actionSpace($id)
    {
        $space = Space::findOne(['id' => $id]);
        if ($space === null) {
            return $this->refuse(404, 'There is no space with that id.');
        }
        $container = $space->contentcontainer_id;

        $headCounts = [];
        foreach ((new Query())->select(['group_id', 'status', 'n' => 'COUNT(*)'])->from('space_membership')
            ->where(['space_id' => $space->id])->groupBy(['group_id', 'status'])->all() as $row) {
            $status = self::label(self::MEMBERSHIP_STATUS, $row['status']);
            // Among members the count is per role: admin, moderator, member.
            $key = $status === 'members' ? (string) $row['group_id'] : $status;
            $headCounts[$key] = (int) $row['n'] + ($headCounts[$key] ?? 0);
        }

        // Which modules run here, as the space's own module manager answers
        // (content/components/ContentContainerModuleManager.php), and whether
        // that was chosen in this space or follows the site's default.
        $chosenHere = array_column(
            (new Query())->select('module_id')->from('contentcontainer_module')
                ->where(['contentcontainer_id' => $container])->all(),
            'module_id',
            'module_id',
        );
        $moduleManager = $space->getModuleManager();
        $modules = [];
        foreach ($moduleManager->getAvailable() as $moduleId => $module) {
            $on = $moduleManager->isEnabled($moduleId);
            $default = ContentContainerModuleManager::getDefaultState(Space::class, $moduleId);
            $modules[$moduleId] = [
                'name' => $module->getName(),
                'state' => $on ? 'on' : 'off',
                'because' => $default === 2
                    ? 'the site turns it on in every space'
                    : (isset($chosenHere[$moduleId]) ? 'chosen in this space' : 'the site\'s default for spaces'),
                'can_be_changed_in_this_space' => $on
                    ? $moduleManager->canDisable($moduleId) : $moduleManager->canEnable($moduleId),
                'site_default' => self::label(self::MODULE_DEFAULT, $default),
            ];
        }

        // What each role may do here, as HumHub's own permission manager
        // answers it (content/components/ContentContainerPermissionManager.php).
        $siteDefaults = [];
        foreach ((new Query())->select(['group_id', 'module_id', 'permission_id'])
            ->from('contentcontainer_default_permission')->where(['contentcontainer_class' => Space::class])
            ->all() as $row) {
            $siteDefaults[$row['group_id']][$row['module_id']][$row['permission_id']] = true;
        }
        $roles = array_keys(Space::getUserGroups());
        $manager = $space->getPermissionManager();
        $permissions = [];
        foreach ($manager->getPermissions() as $permission) {
            $entry = self::describe($permission);
            foreach ($roles as $role) {
                $entry['roles'][$role] = [
                    'state' => self::state($manager->getGroupState($role, $permission)),
                    'because' => $manager->getGroupState($role, $permission, false) !== ''
                        ? 'set in this space'
                        : (isset($siteDefaults[$role][$permission->getModuleId()][$permission->getId()])
                            ? 'the default for every space, set by a system administrator'
                            : 'the module\'s built-in default'),
                    'can_be_changed' => $permission->canChangeState($role),
                ];
            }
            $permissions[self::key($permission)] = $entry;
        }

        $advanced = $space->getAdvancedSettings();
        $settings = (new Query())->select(['module_id', 'name', 'value'])->from('contentcontainer_setting')
            ->where(['contentcontainer_id' => $container])->orderBy(['module_id' => SORT_ASC, 'name' => SORT_ASC])
            ->all();

        return [
            'how_to_read' => self::HOW_TO_READ,
            'id' => (int) $space->id,
            'name' => $space->name,
            'status' => self::label(self::SPACE_STATUS, $space->status),
            // The pages of the space's own settings menu
            // (space/modules/manage/controllers), open to its owner and administrators.
            'where_to_change' => [
                'name_and_description' => $space->createUrl('/space/manage/default/index', [], true),
                'advanced' => $space->createUrl('/space/manage/default/advanced', [], true),
                'access_and_content_visibility' => $space->createUrl('/space/manage/security/index', [], true),
                'permissions' => $space->createUrl('/space/manage/security/permissions', [], true),
                'modules' => $space->createUrl('/space/manage/module/index', [], true),
                'members_and_roles' => $space->createUrl('/space/manage/member/index', [], true),
            ],
            'access' => [
                'visibility' => self::choice(Space::visibilityOptions(), self::VISIBILITY, $space->visibility),
                'join_policy' => self::choice(Space::joinPolicyOptions(), self::JOIN_POLICY, $space->join_policy),
                'new_members_of_the_site_join' => (bool) $space->auto_add_new_members,
                'groups_whose_members_join' => array_column(
                    (new Query())->select(['id' => 'g.id', 'name' => 'g.name'])->from(['gs' => 'group_space'])
                        ->innerJoin(['g' => '{{group}}'], 'g.id = gs.group_id')
                        ->where(['gs.space_id' => $space->id])->all(),
                    'name',
                    'id',
                ),
            ],
            'content' => [
                'new_content_starts_as' => $space->getDefaultContentVisibility() == Content::VISIBILITY_PUBLIC
                    ? 'public: everyone who sees the space sees it'
                    : 'private: only members see it',
                'because' => $space->default_content_visibility === null
                    ? 'the site\'s default for spaces' : 'set in this space',
            ],
            'shown_to_others' => [
                'member_list_hidden' => (bool) $advanced->hideMembers,
                'about_page_hidden' => (bool) $advanced->hideAbout,
                'activities_hidden' => (bool) $advanced->hideActivities,
                'followers_hidden' => (bool) $advanced->hideFollowers,
            ],
            'head_counts' => $headCounts,
            'space_roles' => $roles,
            'modules' => $modules,
            'permissions' => $permissions,
            'settings' => array_map(self::setting(...), $settings),
        ];
    }

    public function actionGroup($id)
    {
        $group = Group::findOne(['id' => $id]);
        if ($group === null) {
            return $this->refuse(404, 'There is no group with that id.');
        }

        $headCounts = [];
        foreach ((new Query())->select(['is_group_manager', 'n' => 'COUNT(*)'])->from('group_user')
            ->where(['group_id' => $group->id])->groupBy('is_group_manager')->all() as $row) {
            $headCounts[$row['is_group_manager'] ? 'managers' : 'members'] = (int) $row['n'];
        }

        // What membership of the group allows across the site, as HumHub's
        // permission manager answers it (user/components/PermissionManager.php).
        $manager = new PermissionManager();
        $permissions = [];
        foreach ($manager->getPermissions() as $permission) {
            $permissions[self::key($permission)] = self::describe($permission) + [
                'state' => self::state($manager->getGroupState($group->id, $permission)),
                'because' => $manager->getGroupState($group->id, $permission, false) !== ''
                    ? 'set for this group' : 'the module\'s built-in default',
                'can_be_changed' => $permission->canChangeState($group->id),
            ];
        }

        return [
            'how_to_read' => self::HOW_TO_READ,
            'id' => (int) $group->id,
            'name' => $group->name,
            'is_admin_group' => (bool) $group->is_admin_group,
            'is_default_group' => (bool) $group->is_default_group,
            'is_protected' => (bool) $group->is_protected,
            'show_at_registration' => (bool) $group->show_at_registration,
            'show_at_directory' => (bool) $group->show_at_directory,
            'where_to_change' => [
                'name_and_flags' => Url::to(['/admin/group/edit', 'id' => $group->id], true),
                'permissions' => Url::to(['/admin/group/manage-permissions', 'id' => $group->id], true),
                'members' => Url::to(['/admin/group/manage-group-users', 'id' => $group->id], true),
            ],
            'head_counts' => $headCounts,
            'spaces_its_members_join' => array_column(
                (new Query())->select(['id' => 's.id', 'name' => 's.name'])->from(['gs' => 'group_space'])
                    ->innerJoin(['s' => 'space'], 's.id = gs.space_id')->where(['gs.group_id' => $group->id])->all(),
                'name',
                'id',
            ),
            'permissions' => $group->is_admin_group
                ? 'every permission: a member of an administrative group passes every check'
                : $permissions,
        ];
    }

    /** Ends the request with a status and a message; for beforeAction and the actions alike. */
    private function refuse(int $status, string $message): bool
    {
        Yii::$app->response->statusCode = $status;
        Yii::$app->response->data = ['code' => $status, 'message' => $message];

        return false;
    }

    private static function setting(array $row): array
    {
        $value = $row['value'];
        $answered = !preg_match(self::NEVER_A_VALUE, $row['name'])
            && (in_array($row['name'], self::TEXT_SETTINGS[$row['module_id']] ?? [], true)
                || preg_match('/^(-?\d{1,6}|true|false|)$/', (string) $value));

        return ['module' => $row['module_id'], 'name' => $row['name'], 'set' => (string) $value !== '']
            + ($answered ? ['value' => $value] : []);
    }

    /** A choice as the site's own page words it, in the site's language, and what it means. */
    private static function choice(array $shownAs, array $means, $value): array
    {
        return ['shown_as' => $shownAs[$value] ?? null, 'means' => self::label($means, $value)];
    }

    private static function key(BasePermission $permission): string
    {
        return $permission->getModuleId() . ':' . self::shortName($permission->getId());
    }

    /** The permission in its own words, as the permission pages show it. */
    private static function describe(BasePermission $permission): array
    {
        return ['title' => $permission->getTitle(), 'description' => $permission->getDescription()];
    }

    private static function state($state): string
    {
        return $state == BasePermission::STATE_ALLOW ? 'allow' : 'deny';
    }

    private static function summary($count)
    {
        return (int) $count > 0 && (int) $count < 5 ? 'under 5' : (int) $count;
    }

    private static function label(array $labels, $value)
    {
        return $labels[(string) $value] ?? self::number($value);
    }

    private static function number($value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private static function shortName(?string $class): string
    {
        return substr((string) strrchr('\\' . $class, '\\'), 1);
    }
}
