<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Core\Cache\MemoryCache\MemoryCache;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Site\Settings;
use Drupal\KernelTests\KernelTestBase;
use Drupal\symfony_mailer\Entity\MailerTransport;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;

/**
 * The entity types of the back office have no JSON:API resource by default.
 *
 * The vactory_decoupled module has too many dependencies to be installed in a
 * Kernel test: a test module runs the same code. Its call from the hook of the
 * module is covered by EntityTypeAlterTest.
 *
 * @coversDefaultClass \Drupal\vactory_decoupled\InternalEntityTypes
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class InternalEntityTypesTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   *
   * The repository of jsonapi_cross_bundles wraps the one of jsonapi_extras,
   * as on a site: it comes after.
   */
  protected static $modules = [
    'backup_migrate',
    'file',
    'jsonapi',
    'jsonapi_extras',
    'jsonapi_cross_bundles',
    'path',
    'path_alias',
    'serialization',
    'symfony_mailer',
    'system',
    'user',
    'webform',
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    // The memory cache of kernel tests serializes what it stores: the JSON:API
    // resource types of jsonapi_extras hold services. A site keeps them as they
    // are, and jsonapi_cross_bundles needs this cache.
    $container->register('cache.jsonapi_resource_types', MemoryCache::class)
      ->addArgument(new Reference('datetime.time'))
      ->addTag('cache_tags_invalidator');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The test module is found in the profile, as on a site.
    $this->setInstallProfile('vactory_starter_kit');
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('webform_submission');
    $this->installSchema('webform', ['webform']);
    // The config of the Webform module brings a "contact" webform.
    $this->installConfig(['backup_migrate', 'jsonapi', 'jsonapi_extras', 'user', 'webform']);
    MailerTransport::create([
      'id' => 'smtp',
      'label' => 'SMTP',
      'plugin' => 'smtp',
      'configuration' => [
        'user' => 'mailer',
        'host' => 'smtp.example.com',
        'port' => 587,
      ],
    ])->save();
    // An account that may read them all: only the internal flag hides them.
    $this->setUpCurrentUser([], [
      'access content',
      'administer backup and migrate',
      'administer mailer',
      'administer webform',
      'administer webform submission',
    ]);
  }

  /**
   * Without the internal flag, JSON:API serves these entity types.
   */
  public function testWithoutClosure(): void {
    [$status, $body] = $this->request('/mailer_transport/mailer_transport');
    $this->assertSame(200, $status);
    $this->assertStringContainsString('smtp.example.com', $body);
    $this->assertSame(200, $this->request('/webform_submission/contact')[0]);
    $this->assertSame(200, $this->request('/webform_submission')[0]);
    $this->assertSame(200, $this->request('/backup_migrate_destination/backup_migrate_destination')[0]);
  }

  /**
   * With it, no resource is left, the one of all the bundles included.
   *
   * @covers ::close
   */
  public function testClosure(): void {
    $this->enableModules(['vactory_decoupled_internal_types_test']);
    $closed = [
      '/mailer_transport/mailer_transport',
      '/webform/webform',
      '/webform_submission/contact',
      '/webform_submission',
      '/backup_migrate_destination/backup_migrate_destination',
      '/backup_migrate_settings/backup_migrate_settings',
    ];
    foreach ($closed as $path) {
      $this->assertSame(404, $this->request($path)[0], $path);
    }
    $this->assertSame(200, $this->request('/user/user')[0]);
  }

  /**
   * A site gives an entity type back in settings.php.
   *
   * @covers ::close
   */
  public function testSiteGivesTypeBack(): void {
    new Settings(Settings::getAll() + ['vactory_decoupled_public_entity_types' => ['webform_submission']]);
    $this->enableModules(['vactory_decoupled_internal_types_test']);
    $this->assertSame(200, $this->request('/webform_submission')[0]);
    $this->assertSame(404, $this->request('/mailer_transport/mailer_transport')[0]);
  }

  /**
   * Requests a JSON:API address and returns the status and the body.
   */
  private function request(string $path): array {
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('router.builder')->rebuild();
    $prefix = $this->config('jsonapi_extras.settings')->get('path_prefix');
    $request = Request::create("/$prefix$path", 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/vnd.api+json']);
    $response = $this->container->get('http_kernel')->handle($request);
    return [$response->getStatusCode(), (string) $response->getContent()];
  }

}
