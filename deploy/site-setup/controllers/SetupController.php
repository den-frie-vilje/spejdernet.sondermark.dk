<?php

namespace denfrievilje\modules\sitesetup\controllers;

use humhub\libs\BasePermission;
use humhub\modules\space\models\Space;
use humhub\modules\user\components\PermissionManager;
use Yii;
use yii\db\Query;
use yii\helpers\Url;
use yii\web\Controller;
use yii\web\Response;

/**
 * GET /api/v1/site-setup: how the site is set up, as one JSON document.
 *
 * The answer is built from named columns only, so nothing reaches it that is
 * not written here. It holds configuration: modules, spaces, groups,
 * permissions, profile fields, custom pages and settings, with head counts
 * and the members in summary (how many, by status, language, year and recent
 * sign-in). It holds no content, no member and no member id, and no free text beyond
 * the names administrators gave spaces, groups, pages and profile fields.
 *
 * The caller is not a HumHub user. It presents the token whose SHA-256 the
 * module's tokenHash setting holds (deploy/entrypoint.d/40-site-setup.sh
 * writes it from SITE_SETUP_TOKEN), so the token opens this document and
 * nothing else on the site. Without a stored hash every request is refused.
 */
class SetupController extends Controller
{
    public $enableCsrfValidation = false;

    private const VISIBILITY = [0 => 'private', 1 => 'registered users', 2 => 'public'];
    private const JOIN_POLICY = [0 => 'invitation only', 1 => 'invitation and application', 2 => 'free'];
    private const SPACE_STATUS = [0 => 'disabled', 1 => 'enabled', 2 => 'archived'];
    private const USER_STATUS = [0 => 'deactivated', 1 => 'enabled', 2 => 'awaiting approval', 3 => 'soft deleted'];
    private const MEMBERSHIP_STATUS = [1 => 'invited', 2 => 'applicants', 3 => 'members'];
    private const MODULE_STATE = [0 => 'disabled', 1 => 'enabled', 2 => 'always enabled', 3 => 'not available'];
    private const PERMISSION_STATE = ['0' => 'deny', '1' => 'allow'];

    // A setting's value is answered when it is a whole number of at most six
    // digits, a boolean or empty, which covers switches, limits and ids. A text value is answered
    // only for the names listed here; every other setting is named with
    // whether it is set, since a text value can be a key, an address or prose.
    private const TEXT_SETTINGS = ['base' => ['name', 'baseUrl', 'defaultLanguage', 'defaultTimeZone']];
    private const NEVER_A_VALUE = '/secret|passw|key|token|salt|hash|dsn|licen[cs]e|credential/i';

    public function beforeAction($action)
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $hash = (string) $this->module->settings->get('tokenHash');
        $header = (string) Yii::$app->request->headers->get('Authorization');
        if ($hash === '' || !preg_match('/^Bearer\s+(\S+)$/', $header, $match)
            || !hash_equals($hash, hash('sha256', $match[1]))) {
            // Answered here, not thrown: HumHub's error page sends a guest
            // who is refused to the sign-in form (controllers/ErrorController.php).
            Yii::$app->response->statusCode = 403;
            Yii::$app->response->data = ['code' => 403, 'message' => 'The site setup needs its token.'];

            return false;
        }

        return parent::beforeAction($action);
    }

    public function actionIndex()
    {
        $spaces = (new Query())
            ->select(['id', 'contentcontainer_id', 'name', 'visibility', 'join_policy', 'status',
                'default_content_visibility', 'auto_add_new_members', 'sort_order'])
            ->from('space')->orderBy('id')->all();
        $spaceOf = array_column($spaces, 'id', 'contentcontainer_id');
        $containers = array_keys($spaceOf);

        $members = [];
        foreach ((new Query())->select(['space_id', 'group_id', 'status', 'n' => 'COUNT(*)'])
            ->from('space_membership')->groupBy(['space_id', 'group_id', 'status'])->all() as $row) {
            $status = self::label(self::MEMBERSHIP_STATUS, $row['status']);
            // Among members the count is per role: admin, moderator, member.
            $key = $status === 'members' ? (string) $row['group_id'] : $status;
            $members[$row['space_id']][$key] = (int) $row['n'] + ($members[$row['space_id']][$key] ?? 0);
        }

        $spaceModules = [];
        foreach ((new Query())->select(['contentcontainer_id', 'module_id', 'module_state'])
            ->from('contentcontainer_module')->where(['contentcontainer_id' => $containers])->all() as $row) {
            $spaceModules[$spaceOf[$row['contentcontainer_id']]][$row['module_id']]
                = self::label(self::MODULE_STATE, $row['module_state']);
        }

        $spacePermissions = [];
        foreach ((new Query())->select(['contentcontainer_id', 'group_id', 'module_id', 'class', 'state'])
            ->from('contentcontainer_permission')->where(['contentcontainer_id' => $containers])->all() as $row) {
            $spacePermissions[$spaceOf[$row['contentcontainer_id']]][] = self::permission($row, 'role');
        }

        $spaceSettings = [];
        foreach ((new Query())->select(['contentcontainer_id', 'module_id', 'name', 'value'])
            ->from('contentcontainer_setting')->where(['contentcontainer_id' => $containers])->all() as $row) {
            $spaceSettings[$spaceOf[$row['contentcontainer_id']]][] = self::setting($row);
        }

        // What each role may do in each space, as HumHub's own permission
        // manager answers it (stored state, then the space default, then the
        // permission's default: content/components/ContentContainerPermissionManager.php),
        // so the answer is the one the site acts on.
        $roles = array_keys(Space::getUserGroups());
        $spaceCatalogue = [];
        $spaceEffective = [];
        $spacePages = [];
        foreach (Space::find()->all() as $model) {
            // The pages of the space's own settings menu
            // (space/modules/manage/controllers), open to its owner and administrators.
            $spacePages[$model->id] = [
                'name_and_description' => $model->createUrl('/space/manage/default/index', [], true),
                'advanced' => $model->createUrl('/space/manage/default/advanced', [], true),
                'visibility_and_join_policy' => $model->createUrl('/space/manage/security/index', [], true),
                'permissions' => $model->createUrl('/space/manage/security/permissions', [], true),
                'modules' => $model->createUrl('/space/manage/module/index', [], true),
                'members_and_roles' => $model->createUrl('/space/manage/member/index', [], true),
            ];
            $manager = $model->getPermissionManager();
            foreach ($manager->getPermissions() as $permission) {
                $key = self::catalogue($spaceCatalogue, $permission);
                foreach ($roles as $role) {
                    $spaceEffective[$model->id][$role][$key] = self::state($manager, $role, $permission);
                }
            }
        }

        foreach ($spaces as &$space) {
            $id = $space['id'];
            $space = [
                'id' => (int) $id,
                'name' => $space['name'],
                'visibility' => self::label(self::VISIBILITY, $space['visibility']),
                'join_policy' => self::label(self::JOIN_POLICY, $space['join_policy']),
                'status' => self::label(self::SPACE_STATUS, $space['status']),
                'default_content_visibility' => self::number($space['default_content_visibility']),
                'auto_add_new_members' => (bool) $space['auto_add_new_members'],
                'sort_order' => self::number($space['sort_order']),
                'where_to_change' => $spacePages[$id] ?? [],
                'head_counts' => $members[$id] ?? [],
                'modules' => $spaceModules[$id] ?? [],
                'permissions_set_in_this_space' => $spacePermissions[$id] ?? [],
                'effective_permissions' => $spaceEffective[$id] ?? [],
                'settings' => $spaceSettings[$id] ?? [],
            ];
        }
        unset($space);

        $groupUsers = [];
        foreach ((new Query())->select(['group_id', 'is_group_manager', 'n' => 'COUNT(*)'])
            ->from('group_user')->groupBy(['group_id', 'is_group_manager'])->all() as $row) {
            $groupUsers[$row['group_id']][$row['is_group_manager'] ? 'managers' : 'members'] = (int) $row['n'];
        }
        $groupSpaces = [];
        foreach ((new Query())->select(['group_id', 'space_id'])->from('group_space')->all() as $row) {
            $groupSpaces[$row['group_id']][] = (int) $row['space_id'];
        }
        $groupPermissions = [];
        foreach ((new Query())->select(['group_id', 'module_id', 'class', 'state'])
            ->from('group_permission')->all() as $row) {
            $groupPermissions[$row['group_id']][] = self::permission($row, null);
        }
        $groupManager = new PermissionManager();
        $groupCatalogue = [];
        $groups = [];
        foreach ((new Query())
            ->select(['id', 'name', 'parent_group_id', 'is_admin_group', 'is_default_group', 'is_protected',
                'show_at_registration', 'show_at_directory', 'notify_users', 'sort_order'])
            ->from('{{group}}')->orderBy('id')->all() as $row) {
            $groups[] = [
                'id' => (int) $row['id'],
                'name' => $row['name'],
                'parent_group_id' => self::number($row['parent_group_id']),
                'is_admin_group' => (bool) $row['is_admin_group'],
                'is_default_group' => (bool) $row['is_default_group'],
                'is_protected' => (bool) $row['is_protected'],
                'show_at_registration' => (bool) $row['show_at_registration'],
                'show_at_directory' => (bool) $row['show_at_directory'],
                'notify_users' => (bool) $row['notify_users'],
                'sort_order' => self::number($row['sort_order']),
                'where_to_change' => [
                    'name_and_flags' => Url::to(['/admin/group/edit', 'id' => $row['id']], true),
                    'permissions' => Url::to(['/admin/group/manage-permissions', 'id' => $row['id']], true),
                    'members' => Url::to(['/admin/group/manage-group-users', 'id' => $row['id']], true),
                ],
                'head_counts' => $groupUsers[$row['id']] ?? [],
                'spaces_new_members_join' => $groupSpaces[$row['id']] ?? [],
                'permissions_set_for_this_group' => $groupPermissions[$row['id']] ?? [],
                'effective_permissions' => $row['is_admin_group']
                    ? 'every permission: an administrative group passes every check'
                    : self::groupStates($groupManager, $groupCatalogue, (int) $row['id']),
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
        $signedIn = (clone $enabled)->select([
            'last_7_days' => 'COALESCE(SUM(last_login >= NOW() - INTERVAL 7 DAY), 0)',
            'last_30_days' => 'COALESCE(SUM(last_login >= NOW() - INTERVAL 30 DAY), 0)',
            'last_90_days' => 'COALESCE(SUM(last_login >= NOW() - INTERVAL 90 DAY), 0)',
            'last_365_days' => 'COALESCE(SUM(last_login >= NOW() - INTERVAL 365 DAY), 0)',
            'never' => 'COALESCE(SUM(last_login IS NULL), 0)',
        ])->one();
        $users['enabled_users_signed_in'] = array_map(self::summary(...), $signedIn);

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
                'sort_order' => self::number($row['sort_order']),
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

        $spaceDefaultPermissions = [];
        foreach ((new Query())->select(['group_id', 'module_id', 'class', 'state'])
            ->from('contentcontainer_default_permission')->where(['contentcontainer_class' => Space::class])
            ->all() as $row) {
            $spaceDefaultPermissions[] = self::permission($row, 'role');
        }

        $modules = [];
        foreach ((new Query())->select(['module_id', 'version'])->from('module_enabled')->orderBy('module_id')
            ->all() as $row) {
            $module = Yii::$app->moduleManager->getModule($row['module_id'], false);
            $configure = $module ? $module->getConfigUrl() : '';
            $modules[] = ['id' => $row['module_id'], 'version' => $row['version']]
                + ($configure ? ['where_to_change' => Url::to($configure, true)] : []);
        }

        return [
            'humhub_version' => Yii::$app->version,
            // The administration pages (admin/controllers), open to system
            // administrators; a space's own pages are listed with the space.
            'where_to_change' => [
                'modules' => Url::to(['/admin/module/list'], true),
                'groups' => Url::to(['/admin/group/index'], true),
                'users' => Url::to(['/admin/user/index'], true),
                'profile_fields' => Url::to(['/admin/user-profile/index'], true),
                'space_defaults' => Url::to(['/admin/space/settings'], true),
                'space_default_permissions' => Url::to(['/admin/space/permissions'], true),
                'sign_in_and_registration' => Url::to(['/admin/authentication/index'], true),
                'settings_general' => Url::to(['/admin/setting/basic'], true),
                'settings_appearance' => Url::to(['/admin/setting/design'], true),
                'settings_files' => Url::to(['/admin/setting/file'], true),
                'settings_mail' => Url::to(['/admin/setting/mailing-server'], true),
                'settings_advanced' => Url::to(['/admin/setting/advanced'], true),
            ],
            'modules' => $modules,
            'users' => $users,
            'how_to_read' => 'A member acts in a space in one role: owner, admin, moderator or member. '
                . 'A signed-in person who is not a member acts as user, and a visitor as guest where guests are let in. '
                . 'effective_permissions is what the site decides for that role; permissions_set_in_this_space lists '
                . 'only the states an administrator changed there. A member of an administrative group passes every '
                . 'check everywhere, and the author of a piece of content may edit and delete it whatever the role. '
                . 'where_to_change names the page on which each thing is changed: a space\'s pages are open to its '
                . 'owner and administrators, the administration pages to system administrators.',
            'space_roles' => $roles,
            'space_permission_catalogue' => $spaceCatalogue,
            'space_default_permissions' => $spaceDefaultPermissions,
            'group_permission_catalogue' => $groupCatalogue,
            'spaces' => $spaces,
            'groups' => $groups,
            'profile_fields' => $profileFields,
            'custom_pages' => $customPages,
            'settings' => array_map(
                self::setting(...),
                (new Query())->select(['module_id', 'name', 'value'])->from('setting')
                    ->orderBy(['module_id' => SORT_ASC, 'name' => SORT_ASC])->all(),
            ),
        ];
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

    /** $subject names who the permission is for: a space role, or null for the group that holds it. */
    private static function permission(array $row, ?string $subject): array
    {
        return ($subject ? [$subject => $row['group_id']] : []) + [
            'module' => $row['module_id'],
            'permission' => self::shortName($row['class']),
            'state' => self::label(self::PERMISSION_STATE, $row['state']),
        ];
    }

    private static function summary($count)
    {
        return (int) $count > 0 && (int) $count < 5 ? 'under 5' : (int) $count;
    }

    /** Notes the permission in the catalogue and returns the key the states are listed under. */
    private static function catalogue(array &$catalogue, BasePermission $permission): string
    {
        $key = $permission->getModuleId() . ':' . self::shortName($permission->getId());
        $catalogue[$key] ??= ['title' => $permission->getTitle(), 'description' => $permission->getDescription()];

        return $key;
    }

    private static function state(PermissionManager $manager, $group, BasePermission $permission): string
    {
        return $manager->getGroupState($group, $permission) == BasePermission::STATE_ALLOW ? 'allow' : 'deny';
    }

    private static function groupStates(PermissionManager $manager, array &$catalogue, int $groupId): array
    {
        $states = [];
        foreach ($manager->getPermissions() as $permission) {
            $states[self::catalogue($catalogue, $permission)] = self::state($manager, $groupId, $permission);
        }

        return $states;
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
