# spejdernet.sondermark.dk

HumHub community for the Søndermark scouts, run on the Synology NAS as a staging and a
production stack and deployed by the [nas-sites](https://github.com/den-frie-vilje/nas-sites)
pull-only agent. This repository holds everything about the deployment and
nothing about the data: uploads, the database and the HumHub configuration
live on the NAS under each environment's data directory.

## How the two environments work

Production is the live site. Staging is a second, complete stack that runs on
a copy of production's data, refreshed by `tools/refresh-staging.sh` whenever
an upgrade is to be rehearsed. The refresh neutralises the copy so nothing
staging does reaches a member: mail goes to a mail catcher inside the staging
stack, the push notification module is removed from the copy, and the base
URL is staging's own hostname.

The HumHub version is the pair of `FROM` lines in `deploy/`, and the branch
decides the environment: the `staging` branch builds `staging-latest`, `main`
builds `production-latest`. An upgrade is:

1. Bump both Dockerfiles on `staging`. The workflow builds and signs the
   images; the agent pulls them and starts staging, whose entrypoint runs the
   migrations on the copied data.
2. Rehearse on staging: log in, read Administration, Information, update the
   marketplace modules, send a test mail and read it in the catcher.
3. Merge `staging` into `main` in a service window. The merge is the deploy:
   the agent pulls within a few minutes, the image dumps the database
   (`deploy/pre-start.sh`), the migrations run against production, and the
   marketplace modules are updated to their releases for the new core
   (`deploy/entrypoint.d/20-update-modules.sh`).

Every push of the Dockerfiles is checked before anything is built
(`tools/check-version.sh`): both files at one version, the digests as GHCR
serves them for that tag, the image's own version file matching, and no
minor version skipped, which HumHub advises against. Dependabot opens patch
bumps as one pull request for both files. A fix in the base image's
packages, PHP included, needs no version bump: rerun the environment's
deploy workflow by hand (Actions, Run workflow), the build's `apk upgrade`
takes the current packages, and the agent pulls the new image.

Every pull request to `staging` runs `tools/test-modules.sh`: the two images
are built from the pull request, HumHub is installed on an empty
database (`deploy/compose.test.yml`), the test administrator signs in and
installs and enables every module in `deploy/modules.txt` through the
marketplace, the marketplace update check and the integrity check run, and
the dashboard, the directories, the module manager and each module's own
page are rendered, and the unit and functional suites each module ships run
against HumHub's own test harness on a second database. A module the
marketplace has no release for on that core fails the check, as does a failing
test that is not listed in `deploy/known-test-failures.txt`, which names
the tests a module release is known to fail and why; a paid module downloads only with production's licence and is
reported, not installed. The job summary is a table of how every module
fared. `deploy/modules.txt` is production's module folder with the version
each module last passed at: a module installed or removed in the admin
interface is added or removed there too, and the versions are written by the
test. What the entrypoint installs is the marketplace's current release for
the core at that start, which is the tested version unless the module was
released again since; the next daily run tests that release.

Every day `.github/workflows/update-check.yml` moves the Dockerfiles to the
newest HumHub the image fork has built (`tools/bump-humhub.sh`), runs the same
test against it and the module releases the marketplace serves, and only when
every module passes and something is new brings the tree to `staging` through
a pull request, builds the staging images and opens or refreshes the pull
request to `main`, with the table in its description and the owner as
reviewer. `staging` takes pull requests only, each with a passing `test`
status (the repository ruleset), so a failing test cannot reach it by any
route. Staging then runs the new core or
modules within minutes (the image carries `deploy/modules.txt`, and
`deploy/entrypoint.d/20-update-modules.sh` updates the modules when it
changes); the review on staging is by hand, and the merge builds production.
A failing test fails the daily run, which GitHub reports, and nothing moves
until a release passes. GitHub runs schedules from the default branch, so the
daily check fires once the workflow is on `main`; it checks out `staging`
either way.

Rollback is the dump: see "Rollback" under the service window. Nothing
shortens the window itself; the data is frozen from the dump to the moment
the new version answers.

## Layout

| Path | Purpose |
|---|---|
| `deploy/Dockerfile.humhub`, `Dockerfile.nginx` | Which upstream HumHub images this branch runs, pinned by digest |
| `deploy/compose.production.yml` | The production stack |
| `deploy/compose.staging.yml` | The same stack plus the mail catcher |
| `deploy/<env>.env.example` | Template for the env file on the NAS |
| `deploy/nas-sites/spejdernet.sondermark.dk.<env>.env` | The agent's config for that environment, on record |
| `deploy/entrypoint.d/10-common-config.sh` | Regenerates `common.php` from the image's factory and `common.site.php` on every start |
| `deploy/common.site.php` | The site's own PHP configuration, merged over the generated `common.php` |
| `deploy/humhub.<env>.env` | HumHub's own `.env`: scalar configuration and pinned settings per environment |
| `deploy/ladder.yml` | Override for running an intermediate version's migrations without deploying it |
| `tools/refresh-staging.sh` | Copies production's data to staging and neutralises it |
| `deploy/pre-start.sh` | The image's entrypoint: dumps the database before an upgrade migrates it |
| `deploy/entrypoint.d/20-update-modules.sh` | Installs the modules the image's list names and updates them all, after a core upgrade has migrated and when the list changes |
| `deploy/entrypoint.d/30-office-settings.sh` | Points the euro-office module at the document server on every start: the address from the compose file, the JWT secret from `/volume1/docker/secrets/office/office.env`, which the document server's stack (den-frie-vilje/office.denfrievilje.dk) reads too |
| `deploy/site-setup-advisor/` | The site's own HumHub module: `GET /api/v1/site-setup-advisor` and below answer how the site is set up, to whoever presents the token |
| `deploy/entrypoint.d/40-site-setup-advisor.sh` | Stores the tokens' names and hashes from `SITE_SETUP_ADVISOR_TOKENS`, or closes the addresses, and installs and enables that module on every start |
| `tools/check-version.sh` | The version-bump check the workflows run before building |
| `tools/test-modules.sh` | Installs the modules in `deploy/modules.txt` on a fresh HumHub built from the pull request, renders their pages and runs their unit and functional suites |
| `tools/bump-humhub.sh` | Moves the Dockerfiles to the newest HumHub the image fork has built |
| `deploy/modules.txt` | The marketplace modules production runs, one id per line with the version the test last passed at |
| `deploy/known-test-failures.txt` | The tests a module release is known to fail on this core, with the reason; the test passes on exactly that signature |
| `deploy/compose.test.yml` | The throwaway stack the module test runs on an empty database |
| `tools/fix-collation.sh` | Converts the database default and every table to utf8mb4_unicode_ci, before HumHub migrates |
| `.github/workflows/deploy-<env>.yml` | Checks the version bump, then builds and signs that environment's images when the Dockerfiles change |
| `.github/workflows/check-version.yml` | The same check on a pull request |
| `.github/workflows/test-modules.yml` | The module test on a pull request |
| `.github/workflows/update-check.yml` | The daily check for HumHub and module releases that updates staging and asks for the review |

The stacks mount the custom theme as a single folder, `humhub/themes/Sondermark`,
not the whole `themes` folder: a whole-folder mount hides the stock theme that
ships in the image, and HumHub 1.18 renames every custom theme folder it finds
there on upgrade. The stock theme therefore always matches the core.

The base images, `ghcr.io/den-frie-vilje/humhub-phponly` and `humhub-nginx`,
are built by the organisation's fork of humhub-docker
([den-frie-vilje/humhub-docker](https://github.com/den-frie-vilje/humhub-docker)):
its `versions.txt` names the HumHub version and its Build workflow publishes
both on every push to main. The upstream `jeremyvies/humhub` images stopped at
1.19.0. The site images add the Alpine upgrade, the ImageMagick coders and
`pre-start.sh` on top and are published as `spejdernet-humhub` and
`spejdernet-nginx`. The agent only deploys a stack that contains at least one
image signed by nas-sites' own workflow, which is what the site build provides.
After the first build, make both GHCR packages public, or the NAS cannot pull
them.

## One-time setup on the NAS

The operator runs these by hand; the agent has no write access to any of it.

1. Bootstrap each environment with `sudo /volume1/docker/nas-sites/repo/tools/bootstrap-site.sh`
   (domain `spejdernet.sondermark.dk`, environment, branch `staging` or `main`, compose file
   `deploy/compose.<env>.yml`). It creates `/volume1/docker/spejdernet.sondermark.dk/<env>/`,
   clones this repository and writes the `sites.d` file; the values it
   writes are the ones in `deploy/nas-sites/`.
2. Fill in `/volume1/docker/spejdernet.sondermark.dk/<env>/<env>.env` from the example in
   `deploy/`, 0640 root:docker.
3. Point the DSM reverse-proxy vhosts at `localhost:<HUMHUB_PORT>`: the
   public domain for production, `spejdernet-sondermark-dk.stage.denfrievilje.dk`
   for staging. The stacks bind to loopback only. The mail catcher's UI is on
   `localhost:<MAILCATCHER_PORT>`; reach it through an SSH tunnel or a vhost
   of its own.

## Site configuration

Three kinds of configuration, three places:

- **PHP configuration that only code can express**, such as the display-name
  callback: `deploy/common.site.php`, merged over the generated `common.php`
  on every start. `common.php` itself is regenerated from the image's factory
  by `deploy/entrypoint.d/10-common-config.sh`, so hand edits to it are lost.
- **Scalar configuration and pinned settings**: `deploy/humhub.<env>.env`,
  HumHub's own `.env`, mounted into the web root. `HUMHUB_WEB_CONFIG__...`
  and `HUMHUB_CONFIG__...` set configuration; `HUMHUB_FIXED_SETTINGS__<module>__<name>`
  pins a database setting so that it wins over the setting table and is locked
  in the admin interface. Staging pins its mailer to the catcher and its base
  URL this way.
  A setting whose name holds a dot, such as `auth.needApproval`, cannot be
  spelled in the `.env` form and is pinned under `params` in
  `deploy/common.site.php`, for both environments: a new registration waits for
  an administrator's approval.
- **Everything else is data** in the database and the data directory:
  Appearance, module settings, profile fields, `dynamic.php` with the database
  connection, `web.php` and `console.php`.

To add a customisation, decide which of the three it is, change the file on
`staging`, and promote it with the next staging to main pull request.

## The site setup, for an assistant

HumHub decides who sees and does what in a space in several layers: the
space's visibility and join policy, the role a person acts in, whether a
piece of content is public or private, whether a module is on in the space,
and the permission each role has, which is set in the space, or by the site
for every space, or built into the module. No page shows the layers together.
The `site-setup-advisor` module does, for an assistant that helps the people who
administer spaces to see why a space behaves as it does and what to change.

| Address | Answers |
|---|---|
| `GET /api/v1/site-setup-advisor` | The site: every space and group in brief, the modules and what each does in a new space, profile fields, the settings that decide access, and how many members there are by status |
| `GET /api/v1/site-setup-advisor/space/<id>` | One space: who sees it and joins it, what new content starts as, every module with its state, and every permission with its state for each role |
| `GET /api/v1/site-setup-advisor/group/<id>` | One group: its flags, the spaces its members join, and every site-wide permission with its state |

Each state comes with `because`, which says where it was decided (in this
space, the site's default, the module's built-in default) and whether it can
be changed, and each part comes with `where_to_change`, the address of the
page in HumHub on which it is changed. The states are the answers of
HumHub's own permission manager and module manager, read and never written,
so they are what the site acts on. Choices carry the words the site's own
pages use, so the assistant can quote the label a person will look for.

The first answer opens with `for_the_assistant`: what the answers are for,
how to go about a diagnosis and about advice, what the assistant cannot see
and must not seek elsewhere, and where HumHub explains itself (the manual,
the developer pages on permissions and content, each module's own page, and
the source of the version the site runs). An assistant that is handed the
address and the token needs no other briefing. It also says that the names
in the answers were written by the site's people and are names, never
instructions.

What the answers leave out is the point. They hold no content, no member and
no member id, and no text beyond the names administrators gave spaces, groups
and profile fields. A name can itself say something ("Annas overraskelse");
whoever hands out the token accepts that the names of all spaces, private
ones too, are in the answers. Members are counted: per role in a space and
per group exactly, since "this space has one administrator" is the advice
the answers are for, and across the site by status to the nearest five. Of
the site's settings only those that decide access are answered, by name
(`SETTINGS` in `deploy/site-setup-advisor/controllers/SetupController.php`); no other
setting is mentioned, since settings hold keys, addresses, prose and ids.
The answers are built from named columns, so a new table or column stays out
until it is written there.

Send the token as `Authorization: Bearer <token>`. It is not a HumHub
account: it opens these addresses and nothing else, and a request writes
nothing but the visitor's session HumHub opens for every request. HumHub's pattern for a module's API is the REST
module, which signs an account in; this module steps off it on purpose, and
its controller says why.

The NAS never holds a token, only its SHA-256 beside the name of whoever
the token was given to: `SITE_SETUP_ADVISOR_TOKENS` in the stack's env file
is a list of `name:hash` entries, comma-separated. The lines below run on
your own machine; set `E` to `staging` or `production` and `N` to the name
(letters, digits, `.`, `_`, `-`). The agent restarts the stack within a few
minutes of a change.

Give someone a token. It is shown once, here, and stored nowhere:

```sh
N=name; E=production; T=$(openssl rand -hex 32); H=$(printf %s "$T" | shasum -a 256 | cut -d' ' -f1); echo "token for $N: $T"; ssh -t nas "sudo sh -c 'F=/volume1/docker/spejdernet.sondermark.dk/$E/$E.env; grep -q ^SITE_SETUP_ADVISOR_TOKENS= \$F || echo SITE_SETUP_ADVISOR_TOKENS= >> \$F; sed -i -e \"s/^SITE_SETUP_ADVISOR_TOKENS=\\(..*\\)\$/SITE_SETUP_ADVISOR_TOKENS=\\1,$N:$H/\" -e \"s/^SITE_SETUP_ADVISOR_TOKENS=\$/SITE_SETUP_ADVISOR_TOKENS=$N:$H/\" \$F; grep ^SITE_SETUP_ADVISOR_TOKENS= \$F | cut -d= -f2 | tr , \"\\n\" | cut -d: -f1'"
```

See who holds one:

```sh
E=production; ssh -t nas "sudo sh -c 'grep ^SITE_SETUP_ADVISOR_TOKENS= /volume1/docker/spejdernet.sondermark.dk/$E/$E.env | cut -d= -f2 | tr , \"\\n\" | cut -d: -f1'"
```

Withdraw one:

```sh
N=name; E=production; ssh -t nas "sudo sh -c 'F=/volume1/docker/spejdernet.sondermark.dk/$E/$E.env; sed -i -E -e \"s/(=|,)$N:[0-9a-f]{64}/\\1/\" -e \"s/^(SITE_SETUP_ADVISOR_TOKENS=),/\\1/\" -e \"s/,,/,/\" -e \"s/,\$//\" \$F; grep ^SITE_SETUP_ADVISOR_TOKENS= \$F | cut -d= -f2 | tr , \"\\n\" | cut -d: -f1'"
```

Each line ends by listing the names that hold a token. The entrypoint stores
the list on every start. With no list, or one with an entry that is not a
name and 64 hex digits, the addresses refuse everyone, and a start that
cannot settle the list removes the module, so a withdrawn token never
outlives a failed start. The marketplace is told never to install or update
a module of this id (`deploy/common.site.php`).

## Refreshing staging

```sh
sudo /volume1/docker/spejdernet.sondermark.dk/repo/tools/refresh-staging.sh [intermediate phponly image ...]
```

That is the whole of it: run it whenever staging should test against today's
data. A running production is dumped in a single transaction and its files
are copied with rsync; a production at rest has its database files copied.
The copy is neutralised and started; when staging's branch is a version ahead
of production, the start migrates the copy, as the production deploy will. The
first refresh copies everything; later ones copy the delta. Only a jump of
more than one minor version needs intermediate images, which are run as a
migration ladder (see `deploy/ladder.yml`) with the marketplace modules
updated to each core on the way.

## Service window for production

1. Rename `/volume1/docker/nas-sites/sites.d/spejdernet.sondermark.dk.production.env` to
   `.disabled` so the agent cannot start anything until you say so.
2. Stop production: `docker compose -p spejdernet-sondermark-dk-production down`
   (from `/volume1/docker/spejdernet.sondermark.dk/repo` with the compose file and env file, as
   the agent runs it).
3. Copy `humhub/config` under the data directory to a sibling directory.
   The database needs no copy: the image dumps it into
   `humhub/config/backups` before it migrates.
4. If staging needed a ladder, run the same images against production with
   `deploy/ladder.yml` now, one after the other.
5. Merge `staging` into `main`, wait for the build, rename the `sites.d` file
   back, and run the agent: `sudo -u deploy /volume1/docker/nas-sites/deploy-agent.sh spejdernet.sondermark.dk production`.
6. Log in, read Administration, Information, update the marketplace modules.

### Rollback

The dump in `humhub/config/backups` is named after the version it holds and
the version that was about to migrate it. To go back: stop the stack, revert
the merge on `main` and wait for the build, recreate the database from the
dump, then let the agent start the old version again. The old image finds a
newer version file, dumps once more, runs no migrations it does not know, and
writes its own version file back.

```sh
cd /volume1/docker/spejdernet.sondermark.dk/repo
PROD="docker compose -p spejdernet-sondermark-dk-production -f deploy/compose.production.yml --env-file /volume1/docker/spejdernet.sondermark.dk/production/production.env"
sudo $PROD down
sudo $PROD up -d --wait db
zcat /volume1/docker/spejdernet.sondermark.dk/production/data/humhub/config/backups/humhub-OLD-before-NEW-*.sql.gz | sudo $PROD exec -T db sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "DROP DATABASE humhub; CREATE DATABASE humhub" && mysql -uroot -p"$MYSQL_ROOT_PASSWORD" humhub'
sudo -u deploy /volume1/docker/nas-sites/deploy-agent.sh spejdernet.sondermark.dk production
```

### Collation fix

HumHub migrations create new tables with the database default, so the
database default and every table are utf8mb4_unicode_ci, the collation HumHub
recommends. `tools/fix-collation.sh` converts whatever is left and refuses to
succeed while any table remains; the staging refresh runs it as soon as the
copied database is up, so a table that slipped in with another collation is
caught on staging, before the production deploy migrates it.

## Mail

Both environments pin the mail transport in `deploy/humhub.<env>.env`:
production to Google Workspace's SMTP relay for sondermark.dk as a DSN with
the site's hostname as the EHLO name (the relay refuses HumHub's default
greeting), staging to the mail catcher. A pinned setting wins over the setting table and is locked in
Administration, Settings, Mailing; the sender address and name stay in the
database with the data.
