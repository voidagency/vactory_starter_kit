<?php

namespace Drupal\Tests\vactory_api_key_auth\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\vactory_api_key_auth\Entity\ApiKey;
use Symfony\Component\HttpFoundation\Request;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Keys stored in clear by 3.4.1 or before (Redmine #71760).
 *
 * They keep working until the database updates convert them, and signal
 * their use (deprecated in 3.4.2, refused from 3.6.0). The update
 * vactory_api_key_auth_post_update_hash_api_keys() stores their fingerprint;
 * clients keep the same key.
 *
 * @group vactory_api_key_auth
 * @group legacy
 */
#[RunTestsInSeparateProcesses]
class ApiKeyInClearTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'vactory_api_key_auth'];

  /**
   * The deprecation message of a key stored in clear.
   */
  private const DEPRECATION = 'An API key stored in clear in vactory_api_key_auth.api_key.* is deprecated in vactory_starter_kit:3.4.2 and is no longer accepted from vactory_starter_kit:3.6.0. Run the database updates or save the key again. See https://github.com/voidagency/vactory_starter_kit/pull/1215';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('system', ['sequences']);
  }

  /**
   * Writes an API key as 3.4.1 stored it: the key in clear.
   */
  protected function writeKeyInClear(string $id, string $key, ?int $uid): void {
    $this->config("vactory_api_key_auth.api_key.$id")->setData([
      'uuid' => $this->container->get('uuid')->generate(),
      'langcode' => 'en',
      'status' => TRUE,
      'dependencies' => [],
      'id' => $id,
      'label' => $id,
      'key' => $key,
      'user_uuid' => $uid,
    ])->save();
  }

  /**
   * A key in clear still opens its routes, and signals it.
   */
  public function testKeyInClearStillAccepted(): void {
    $key = bin2hex(random_bytes(16));
    $account = $this->createUser();
    $this->writeKeyInClear('legacy', $key, (int) $account->id());

    $this->expectDeprecation(self::DEPRECATION);
    $request = Request::create('/test');
    $request->headers->set('apikey', $key);
    $this->assertSame($account->id(), $this->container->get('authentication.vactory_api_key_auth')->authenticate($request)?->id());

    $this->container->get('request_stack')->push($request);
    $this->assertTrue($this->container->get('vactory_api_key_auth.access_check')->access()->isAllowed());
    $this->container->get('request_stack')->pop();

    $this->assertFalse(ApiKey::load('legacy')->matchesKey($key . 'x'));
  }

  /**
   * The update stores a fingerprint of each key; clients keep their key.
   */
  public function testUpdateHashesKeys(): void {
    $account = $this->createUser();
    $first = bin2hex(random_bytes(16));
    $second = bin2hex(random_bytes(16));
    $this->writeKeyInClear('first', $first, (int) $account->id());
    $this->writeKeyInClear('second', $second, NULL);
    $hashed = bin2hex(random_bytes(16));
    ApiKey::create(['id' => 'hashed', 'label' => 'Hashed', 'key' => $hashed])->save();
    $fingerprint = ApiKey::load('hashed')->key;

    // On a site installed before 3.4.2, drush updb lists it as pending.
    $function = 'vactory_api_key_auth_post_update_hash_api_keys';
    $existing = $this->container->get('keyvalue')->get('post_update');
    $existing->set('existing_updates', array_values(array_diff($existing->get('existing_updates', []), [$function])));
    $this->assertContains($function, $this->container->get('update.post_update_registry')->getPendingUpdateFunctions());
    // Run as drush updb does: core's batch operation for a post update.
    require_once $this->root . '/core/includes/update.inc';
    $context = ['sandbox' => [], 'results' => []];
    update_invoke_post_update($function, $context);
    $this->assertTrue($context['results']['vactory_api_key_auth']['hash_api_keys']['results']['success'] ?? FALSE);
    $this->assertNotContains($function, $this->container->get('update.post_update_registry')->getPendingUpdateFunctions(), 'Recorded as run.');
    $message = (string) $context['results']['vactory_api_key_auth']['hash_api_keys']['results']['query'];
    $this->assertStringContainsString('2 API key(s)', $message);
    $this->assertStringContainsString('first, second', $message);

    $storage = $this->container->get('config.storage');
    $this->assertSame(ApiKey::hashKey($first), $storage->read('vactory_api_key_auth.api_key.first')['key']);
    $this->assertSame(ApiKey::hashKey($second), $storage->read('vactory_api_key_auth.api_key.second')['key']);
    $this->assertSame($fingerprint, $storage->read('vactory_api_key_auth.api_key.hashed')['key'], 'A fingerprint is not hashed twice.');

    // Same key, no deprecation: it is no longer stored in clear.
    $request = Request::create('/test');
    $request->headers->set('apikey', $first);
    $this->assertSame($account->id(), $this->container->get('authentication.vactory_api_key_auth')->authenticate($request)?->id());

    // Run again (function called directly, it is recorded as run): nothing to
    // do.
    $this->assertStringContainsString('nothing to do', (string) vactory_api_key_auth_post_update_hash_api_keys());
  }

}
