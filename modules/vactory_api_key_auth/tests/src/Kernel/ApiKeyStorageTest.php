<?php

namespace Drupal\Tests\vactory_api_key_auth\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\vactory_api_key_auth\Entity\ApiKey;

/**
 * What the api_key config entity stores, exports and lists (Redmine #71760).
 *
 * @group vactory_api_key_auth
 */
class ApiKeyStorageTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'vactory_api_key_auth'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('system', ['sequences']);
  }

  /**
   * The key saved in the configuration, hence in every export.
   */
  public function testStoredKey(): void {
    $key = bin2hex(random_bytes(16));
    ApiKey::create([
      'id' => 'stored',
      'label' => 'Stored',
      'key' => $key,
      'user_uuid' => (int) $this->createUser()->id(),
    ])->save();

    // What drush cex or a Features export writes.
    $exported = $this->container->get('config.storage')->read('vactory_api_key_auth.api_key.stored');
    // Until 3.4.1: the key itself.
    $this->assertSame($key, $exported['key']);

    // The back-office list shows it.
    $row = $this->container->get('entity_type.manager')->getListBuilder('api_key')->buildRow(ApiKey::load('stored'));
    $this->assertSame($key, (string) $row['key']);
  }

}
