<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Consolidation\AnnotatedCommand\AnnotatedCommandFactory;
use Drupal\consumers\Entity\Consumer;
use Drupal\consumers\Entity\ConsumerInterface;
use Drupal\Core\Cache\NullBackend;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Oauth2ScopeInterface;
use Drupal\Tests\simple_oauth\Functional\SimpleOauthTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use Drush\Config\DrushConfig;
use Drush\Runtime\ServiceManager;
use Drush\SiteAlias\ProcessManager;
use League\Container\Container as DrushContainer;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Request;

/**
 * Scopes of the editorial roles on the client of the front (Redmine #73254).
 *
 * The front asks for its tokens with the password grant, without scope: an
 * editor gets the permissions of their roles (drafts, reserved content) only
 * when the client has these roles as default scopes. A new site gives them to
 * the client created at install; an existing site runs the Drush command.
 * Tokens are requested on /oauth/token and used on JSON:API, as the front
 * does.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class FrontClientScopesTest extends KernelTestBase {

  use SimpleOauthTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
  ];

  /**
   * {@inheritdoc}
   *
   * Config of the dependencies of vactory_decoupled whose keys have no
   * schema, as in JsonapiSettingsInstallTest.
   */
  protected static $configSchemaCheckerExclusions = [
    // Listed in vactory_core/tests/fixtures/shipped-config-missing-schema.txt
    // (Redmine #71770).
    'core.entity_form_display.block_content.vactory_banner.default',
    'core.entity_form_display.paragraph.vactory_component.default',
    'core.entity_form_display.paragraph.vactory_paragraph_block.default',
    'core.entity_form_display.paragraph.vactory_paragraph_multi_template.default',
    'core.entity_form_display.paragraph.views_reference.default',
    'core.entity_view_display.media.audio.default',
    'core.entity_view_display.media.video.default',
    'field.field.block_content.vactory_block_component.field_dynamic_block_components',
    'field.field.paragraph.vactory_component.field_vactory_component',
    'field.field.paragraph.vactory_paragraph_tab.field_tab_templates',
    'vactory_decoupled_breadcrumb.settings',
    'vactory_dynamic_field.settings',
    'metatag.metatag_defaults.node',
  ];

  /**
   * Password of the test accounts.
   */
  private const PASSWORD = 'Test-Pass-73254!';

  /**
   * Secret of the clients.
   */
  private const SECRET = 'secret-73254';

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    // The memory cache of kernel tests serializes what it stores: the JSON:API
    // resource types of jsonapi_extras hold services. Not cached here.
    if ($container->hasDefinition('cache.jsonapi_resource_types')) {
      $container->register('cache.jsonapi_resource_types', NullBackend::class)
        ->addArgument('jsonapi_resource_types');
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (version_compare(\Drupal::VERSION, '11.1', '<')) {
      $this->markTestSkipped('Drupal 11.1+ only: grouped module install, as in JsonapiSettingsInstallTest.');
    }
    // The module lives in the profile: it is only discovered when the
    // profile is the install profile.
    $this->setInstallProfile('vactory_starter_kit');
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user']);
    $this->installSchema('user', ['users_data']);
    $installer = $this->container->get('module_installer');
    // Same calls as JsonapiSettingsInstallTest: the dependencies that do not
    // need jsonapi, then jsonapi and vactory_decoupled together.
    $installer->install([
      'decoupled_router',
      'simple_oauth',
      'simple_oauth_password_grant',
      'vactory_api_key_auth',
      'media',
      'viewsreference',
      'vactory_paragraphs',
      'social_auth',
      'vactory_decoupled_breadcrumb',
      'user_registrationpassword',
      'ultimate_cron',
      'vactory_dynamic_field_dummy',
      'backup_migrate',
      'captcha',
      'editor',
      'file_entity',
      'shortcut',
    ]);
    $installer->install(['jsonapi', 'jsonapi_extras', 'vactory_decoupled']);
    // Gives "view any unpublished content", as on the sites.
    $installer->install(['content_moderation']);
    mkdir($this->siteDirectory . '/keys', 0775);
    foreach (['public' => $this->publicKey, 'private' => $this->privateKey] as $name => $key) {
      $path = "{$this->siteDirectory}/keys/$name.key";
      file_put_contents($path, $key);
      chmod($path, 0660);
      $this->config('simple_oauth.settings')->set($name . '_key', $path)->save();
    }
    // No captcha on the login route in the test.
    $this->config('vactory_decoupled.settings')->set('routes', '')->save();
    // User 1 bypasses every access check: taken before the test accounts.
    $this->createUser();
  }

  /**
   * New site: the client created at install has the editorial role scopes.
   *
   * The profile ships its roles in its own config; when it is installed,
   * hook_modules_installed() fires for it, as at the end of a site install.
   */
  public function testNewSiteDefaultClient(): void {
    // The editorial roles shipped by the profile; super_administrator is not
    // there: only the roles that exist get a scope.
    foreach (['administrator', 'master', 'webmaster'] as $rid) {
      Role::create(['id' => $rid, 'label' => ucfirst($rid)])->save();
    }
    user_role_grant_permissions('webmaster', ['access content', 'view any unpublished content']);
    $this->container->get('module_handler')->invokeAll('modules_installed', [['vactory_starter_kit'], FALSE]);

    $client = $this->defaultClient();
    $this->assertSame(['administrator', 'master', 'webmaster'], $this->scopeIds($client));
    foreach (['administrator', 'master', 'webmaster'] as $rid) {
      $scope = Oauth2Scope::load($rid);
      $this->assertSame(Oauth2ScopeInterface::GRANULARITY_ROLE, $scope->get('granularity_id'));
      $this->assertTrue($scope->isGrantTypeEnabled('password'), $rid);
      $this->assertTrue($scope->isGrantTypeEnabled('refresh_token'), $rid);
    }
    $this->assertNull(Oauth2Scope::load('super_administrator'));

    // A project sets the secret of the client of its front. Long expiry: the
    // request time of a kernel test is the time it started, minutes before.
    $client->set('secret', self::SECRET)->set('access_token_expiration', 86400)->save();
    NodeType::create(['type' => 'page_73254', 'name' => 'Page'])->save();
    $this->container->get('router.builder')->rebuild();
    $draft = Node::create(['type' => 'page_73254', 'title' => 'Draft 73254', 'status' => 0, 'uid' => 1]);
    $draft->save();

    $webmaster = $this->createUser([], NULL, FALSE, ['pass' => self::PASSWORD, 'roles' => ['webmaster']]);
    $token = $this->passwordToken($client, $webmaster);
    $this->assertEqualsCanonicalizing(['authenticated', 'webmaster'], $this->tokenRoles($token));
    $this->assertSame(200, $this->jsonApiStatus($draft, $token), 'Webmaster reads the draft through the front.');

    // A token never gets more than its user: no editorial role, no draft.
    $member = $this->createUser([], NULL, FALSE, ['pass' => self::PASSWORD]);
    $token = $this->passwordToken($client, $member);
    $this->assertSame(['authenticated'], $this->tokenRoles($token));
    $this->assertSame(403, $this->jsonApiStatus($draft, $token), 'A user without editorial role does not read the draft.');
  }

  /**
   * Existing site: the Drush command gives the scopes to the client.
   */
  public function testDrushCommand(): void {
    foreach (['administrator', 'webmaster', 'editor_73254'] as $rid) {
      Role::create(['id' => $rid, 'label' => ucfirst($rid)])->save();
    }
    // As simple_oauth_update_8604 left it: a scope per role, not opened to
    // the password grant yet.
    Oauth2Scope::create([
      'name' => 'administrator',
      'description' => 'Administrator',
      'grant_types' => [
        'authorization_code' => ['status' => TRUE],
        'client_credentials' => ['status' => TRUE],
        'refresh_token' => ['status' => TRUE],
      ],
      'granularity_id' => Oauth2ScopeInterface::GRANULARITY_ROLE,
      'granularity_configuration' => [Oauth2ScopeInterface::GRANULARITY_ROLE => 'administrator'],
    ])->save();
    $other = Oauth2Scope::create([
      'name' => 'other_73254',
      'description' => 'Other',
      'grant_types' => ['password' => ['status' => TRUE]],
      'granularity_id' => Oauth2ScopeInterface::GRANULARITY_PERMISSION,
      'granularity_configuration' => [Oauth2ScopeInterface::GRANULARITY_PERMISSION => 'access content'],
    ]);
    $other->save();
    $front = Consumer::create([
      'label' => 'Front',
      'client_id' => 'front_73254',
      'secret' => self::SECRET,
      'grant_types' => ['password', 'refresh_token'],
      'scopes' => [['scope_id' => $other->id()]],
    ]);
    $front->save();
    [$command, $output, $defaults] = $this->drushCommand();

    // Without --roles: the editorial roles of the profile that exist.
    $command->frontClientScopes('front_73254', $defaults);
    $text = $output->fetch();
    $this->assertStringContainsString('Scopes created: webmaster.', $text);
    $this->assertStringContainsString('Scopes opened to the user grants: administrator, webmaster.', $text);
    $this->assertStringContainsString('Default scopes added to the client: administrator, webmaster.', $text);
    $this->assertSame(['administrator', 'other_73254', 'webmaster'], $this->scopeIds($this->reload($front)));
    $this->assertTrue(Oauth2Scope::load('administrator')->isGrantTypeEnabled('password'));

    // Idempotent.
    $command->frontClientScopes('front_73254', $defaults);
    $this->assertStringContainsString('Nothing to do', $output->fetch());
    $this->assertSame(['administrator', 'other_73254', 'webmaster'], $this->scopeIds($this->reload($front)));

    // By entity id, with the roles of the project.
    $command->frontClientScopes((string) $front->id(), ['roles' => 'editor_73254, webmaster'] + $defaults);
    $this->assertStringContainsString('Default scopes added to the client: editor_73254.', $output->fetch());
    $this->assertSame(['administrator', 'editor_73254', 'other_73254', 'webmaster'], $this->scopeIds($this->reload($front)));

    // An unknown role changes nothing.
    try {
      $command->frontClientScopes('front_73254', ['roles' => 'webmaster,no_such_role'] + $defaults);
      $this->fail('An unknown role is refused.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertStringContainsString('no_such_role', $e->getMessage());
    }

    // An unknown client is refused.
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Unknown client: no_such_client.');
    $command->frontClientScopes('no_such_client', $defaults);
  }

  /**
   * Builds the command as Drush does after bootstrap.
   *
   * @return array
   *   The command handler, its output, and its default options as Drush
   *   reads them from the command.
   */
  private function drushCommand(): array {
    $config = new DrushConfig();
    $manager = new ServiceManager($this->classLoader, $config, new NullLogger());
    $drush = new DrushContainer();
    $drush->addShared('config', $config);
    $drush->addShared('logger', new NullLogger());
    $drush->addShared('process.manager', new ProcessManager());
    $drush->addShared('input', new ArrayInput([]));
    $output = new BufferedOutput();
    $drush->addShared('output', $output);
    $path = $this->root . '/' . $this->container->get('extension.list.module')->getPath('vactory_decoupled') . '/src/Drush/';
    $classes = $manager->discoverModuleCommands([$path], '\\Drupal\\vactory_decoupled\\Drush');
    $handlers = $manager->instantiateServices($classes, $drush, $this->container);
    $factory = new AnnotatedCommandFactory();
    foreach ($handlers as $handler) {
      foreach ($factory->getCommandInfoListFromClass($handler) as $info) {
        if ($info->getName() === 'vactory-decoupled:front-client-scopes') {
          return [$handler, $output, $info->options()->getValues()];
        }
      }
    }
    $this->fail('Command vactory-decoupled:front-client-scopes not built by Drush.');
  }

  /**
   * Returns the client created at install.
   */
  private function defaultClient(): ConsumerInterface {
    $clients = $this->container->get('entity_type.manager')->getStorage('consumer')->loadByProperties(['is_default' => TRUE]);
    $this->assertCount(1, $clients);
    return reset($clients);
  }

  /**
   * Reloads a client.
   */
  private function reload(ConsumerInterface $client): ConsumerInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('consumer');
    $storage->resetCache();
    return $storage->load($client->id());
  }

  /**
   * Returns the default scope ids of a client, sorted.
   */
  private function scopeIds(ConsumerInterface $client): array {
    $ids = array_column($client->get('scopes')->getValue(), 'scope_id');
    sort($ids);
    return $ids;
  }

  /**
   * Requests a password token without scope, as the front does.
   */
  private function passwordToken(ConsumerInterface $client, UserInterface $account): string {
    $request = Request::create('/oauth/token', 'POST', [
      'grant_type' => 'password',
      'client_id' => $client->get('client_id')->value,
      'client_secret' => self::SECRET,
      'username' => $account->getAccountName(),
      'password' => self::PASSWORD,
    ]);
    $response = $this->container->get('http_kernel')->handle($request);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    return json_decode((string) $response->getContent(), TRUE)['access_token'];
  }

  /**
   * Roles of the account the authentication provider builds from a token.
   */
  private function tokenRoles(string $token): array {
    $request = Request::create('/api');
    $request->headers->set('Authorization', 'Bearer ' . $token);
    $account = $this->container->get('simple_oauth.authentication.simple_oauth')->authenticate($request);
    $this->assertNotNull($account);
    $roles = $account->getRoles();
    sort($roles);
    return $roles;
  }

  /**
   * Status of the JSON:API resource of a node, read with a token.
   */
  private function jsonApiStatus(Node $node, string $token): int {
    $request = Request::create('/api/node/page_73254/' . $node->uuid());
    $request->headers->set('Authorization', 'Bearer ' . $token);
    $request->headers->set('Accept', 'application/vnd.api+json');
    return $this->container->get('http_kernel')->handle($request)->getStatusCode();
  }

}
