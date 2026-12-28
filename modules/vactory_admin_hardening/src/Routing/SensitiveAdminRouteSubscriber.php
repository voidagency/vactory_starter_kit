<?php

namespace Drupal\vactory_admin_hardening\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Drupal\Core\Site\Settings;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\RouteCollection;

/**
 * Denies web access to sensitive administration surfaces.
 *
 * These admin routes give whoever can reach them far more than their
 * permission suggests, and are never needed over the web here:
 *
 * - The migrate administration UI. Migrations run arbitrary process plugins;
 *   they are driven through Drush (which bypasses the router).
 * - The core configuration UI (import/export/sync). Configuration is managed
 *   through Features and Drush; the single-import page in particular can create
 *   arbitrary config entities. Features has its own UI under
 *   "/admin/config/development/features" (routes named "features.*") which is
 *   intentionally NOT blocked.
 * - The restore, download and manual backup forms of backup_migrate, and the
 *   forms that add or edit its sources and destinations (Redmine #73308): a
 *   backup holds the whole database, and a source or destination is a
 *   directory of the server. Scheduled backups (cron) keep using the existing
 *   destinations; the list of backups, the settings, the schedules and the
 *   lists of sources and destinations stay reachable. A source or destination
 *   is changed through configuration (Features, Drush). Use Drush instead:
 *   get a dump with "drush sql:dump" ("--gzip --result-file=..." if needed),
 *   restore it with "drush sql:cli < backup.sql", then "drush cr". The
 *   profile no longer requires backup_migrate; this applies to a project that
 *   requires it itself.
 *
 * Every matching route is denied for everyone, including uid 1.
 *
 * The JSON routes of core that log in, send a password reset mail or create an
 * account are denied too (Redmine #73383).
 * The login route of the decoupled fronts ("POST /oauth/login-token") and the
 * HTML forms are not touched. A site that needs some of them lists them in
 * settings.php, then rebuilds the router ("drush cr"):
 *
 * @code
 * $settings['vactory_admin_hardening_allow_core_json_user_routes'] = ['user.login.http'];
 * @endcode
 *
 * Only the boolean TRUE reopens all of them; any other value is read as a list
 * of route names, and a name that is not one of these routes is logged as a
 * warning on the "vactory_admin_hardening" channel.
 *
 * The page of a file (File Entity) is an administration page: it asks for the
 * "access administration pages" permission on top of the access to the file
 * (Redmine #73393). The file itself stays at its own address. A project that
 * publishes these pages opens them again in settings.php, then rebuilds the
 * router:
 *
 * @code
 * $settings['vactory_admin_hardening_public_file_pages'] = TRUE;
 * @endcode
 */
class SensitiveAdminRouteSubscriber extends RouteSubscriberBase {

  /**
   * Path prefixes denied over HTTP.
   *
   * "/admin/config/development/configuration" matches the core config UI but
   * not "/admin/config/development/features" (Features). backup_migrate is
   * matched by route name, not by path, so that only some of its routes are
   * denied.
   */
  protected const DENIED_PATH_PREFIXES = [
    // Migrate framework UI.
    '/admin/structure/migrate',
    '/admin/structure/migration',
    '/admin/config/system/migrate-plugin',
    '/admin/reports/migration-messages',
    // Core configuration manager UI (config.* routes).
    '/admin/config/development/configuration',
  ];

  /**
   * Route name prefixes denied over HTTP.
   *
   * The migration config entities exposed over JSON:API.
   */
  protected const DENIED_ROUTE_NAME_PREFIXES = [
    'jsonapi.migration--',
    'jsonapi.migration_group--',
  ];

  /**
   * Route names denied over HTTP, matched exactly.
   *
   * Routes of backup_migrate 5.x: restore, download, the quick and advanced
   * manual backup forms (their "Download" destination sends the backup to the
   * browser), and the add and edit forms of sources and destinations (the type
   * is chosen in the add form itself).
   */
  protected const DENIED_ROUTE_NAMES = [
    'backup_migrate.quick_backup',
    'backup_migrate.advanced_backup',
    'backup_migrate.restore',
    'entity.backup_migrate_destination.backup_restore',
    'entity.backup_migrate_destination.backup_download',
    'entity.backup_migrate_destination.add_form',
    'entity.backup_migrate_destination.edit_form',
    'entity.backup_migrate_source.add_form',
    'entity.backup_migrate_source.edit_form',
  ];

  /**
   * JSON routes of core that take credentials or create accounts.
   *
   * Login, password reset mail and REST registration (when the
   * "user_registration" resource is enabled). "user.login_status.http" (reads
   * whether the session is logged in) and "user.logout.http" (needs a session
   * and its CSRF token) take no credentials and stay open.
   */
  protected const CORE_JSON_USER_ROUTES = [
    'user.login.http',
    'user.pass.http',
    'rest.user_registration.POST',
  ];

  /**
   * Setting that reopens core JSON user routes: TRUE or a list of route names.
   */
  protected const ALLOW_CORE_JSON_USER_ROUTES_SETTING = 'vactory_admin_hardening_allow_core_json_user_routes';

  /**
   * Page of a file, from File Entity.
   */
  protected const FILE_PAGE_ROUTE = 'entity.file.canonical';

  /**
   * Setting that gives the pages of files back to everyone: TRUE only.
   */
  protected const PUBLIC_FILE_PAGES_SETTING = 'vactory_admin_hardening_public_file_pages';

  /**
   * Constructs the subscriber.
   *
   * @param \Psr\Log\LoggerInterface|null $logger
   *   The "vactory_admin_hardening" logger channel.
   */
  public function __construct(protected ?LoggerInterface $logger = NULL) {
  }

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection) {
    foreach ($collection as $name => $route) {
      if ($this->matchesPath($route->getPath()) || $this->matchesName($name)) {
        // Deny for everyone, including uid 1: use Drush or Features instead.
        $route->setRequirement('_access', 'FALSE');
      }
    }
    foreach ($this->deniedCoreJsonUserRoutes() as $name) {
      // By name: vactory_espace_prive moves "user.login.http" to its own path.
      $collection->get($name)?->setRequirement('_access', 'FALSE');
    }
    if (Settings::get(self::PUBLIC_FILE_PAGES_SETTING, FALSE) !== TRUE) {
      $collection->get(self::FILE_PAGE_ROUTE)?->setRequirement('_permission', 'access administration pages');
    }
  }

  /**
   * The core JSON user routes to deny, minus those reopened in settings.php.
   *
   * @return string[]
   *   Route names.
   */
  protected function deniedCoreJsonUserRoutes(): array {
    $allowed = Settings::get(self::ALLOW_CORE_JSON_USER_ROUTES_SETTING, []);
    // Strictly TRUE: "1", 1 or "all" are read as route names.
    if ($allowed === TRUE) {
      return [];
    }
    $allowed = array_map('strval', (array) $allowed);
    foreach (array_diff($allowed, self::CORE_JSON_USER_ROUTES) as $unknown) {
      $this->logger?->warning('Unknown route "@route" in $settings[\'@setting\']: it reopens nothing. Expected: @expected, or TRUE.', [
        '@route' => $unknown,
        '@setting' => self::ALLOW_CORE_JSON_USER_ROUTES_SETTING,
        '@expected' => implode(', ', self::CORE_JSON_USER_ROUTES),
      ]);
    }
    return array_values(array_diff(self::CORE_JSON_USER_ROUTES, $allowed));
  }

  /**
   * Whether a path is under one of the denied prefixes.
   */
  protected function matchesPath(string $path): bool {
    foreach (self::DENIED_PATH_PREFIXES as $prefix) {
      if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Whether a route name is denied, or starts with a denied prefix.
   */
  protected function matchesName(string $name): bool {
    if (in_array($name, self::DENIED_ROUTE_NAMES, TRUE)) {
      return TRUE;
    }
    foreach (self::DENIED_ROUTE_NAME_PREFIXES as $prefix) {
      if (str_starts_with($name, $prefix)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
