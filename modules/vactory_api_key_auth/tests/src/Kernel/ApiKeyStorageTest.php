<?php

namespace Drupal\Tests\vactory_api_key_auth\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\vactory_api_key_auth\Entity\ApiKey;
use Symfony\Component\HttpFoundation\Request;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * What the api_key config entity stores, exports and lists (Redmine #71760).
 *
 * Until 3.4.1 the key itself was stored, so every export (drush cex,
 * Features) wrote it in clear. Since 3.4.2 only a fingerprint is stored, and
 * clients keep sending the same key.
 *
 * @group vactory_api_key_auth
 */
#[RunTestsInSeparateProcesses]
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
    $this->installConfig(['system']);
    $this->installEntitySchema('user');
    $this->installSchema('system', ['sequences']);
  }

  /**
   * The key saved in the configuration, hence in every export.
   */
  public function testStoredKey(): void {
    $key = bin2hex(random_bytes(16));
    $account = $this->createUser();
    ApiKey::create([
      'id' => 'stored',
      'label' => 'Stored',
      'key' => $key,
      'user_uuid' => (int) $account->id(),
    ])->save();

    // What drush cex or a Features export writes.
    $exported = $this->container->get('config.storage')->read('vactory_api_key_auth.api_key.stored');
    // Behavior changed in 3.4.2: a fingerprint, not the key.
    $this->assertSame('sha256:' . hash('sha256', $key), $exported['key']);
    $this->assertStringNotContainsString($key, serialize($exported));

    // The back-office list no longer shows it.
    $row = $this->container->get('entity_type.manager')->getListBuilder('api_key')->buildRow(ApiKey::load('stored'));
    $this->assertStringNotContainsString($key, (string) $row['key']);

    // The client keeps sending the key itself.
    $this->assertSame($account->id(), $this->authenticate($key)?->id());
    $this->assertNull($this->authenticate($exported['key']), 'The fingerprint is not a key.');
    $this->assertNull($this->authenticate($key . 'x'));
  }

  /**
   * An older YAML with a key in clear, imported by drush cim or Features.
   */
  public function testImportOfKeyInClear(): void {
    $key = bin2hex(random_bytes(16));
    $account = $this->createUser();
    $sync = $this->container->get('config.storage.sync');
    $this->copyConfig($this->container->get('config.storage'), $sync);
    $sync->write('vactory_api_key_auth.api_key.imported', [
      'uuid' => $this->container->get('uuid')->generate(),
      'langcode' => 'en',
      'status' => TRUE,
      'dependencies' => [],
      'id' => 'imported',
      'label' => 'Imported',
      'key' => $key,
      'user_uuid' => (int) $account->id(),
    ]);
    $this->configImporter()->import();

    $stored = $this->container->get('config.storage')->read('vactory_api_key_auth.api_key.imported');
    $this->assertSame('sha256:' . hash('sha256', $key), $stored['key']);
    $this->assertSame($account->id(), $this->authenticate($key)?->id());
  }

  /**
   * Editing a key keeps it unless a new one is typed.
   */
  public function testEditKeepsTheKey(): void {
    $key = bin2hex(random_bytes(16));
    $api_key = ApiKey::create(['id' => 'edited', 'label' => 'Edited', 'key' => $key]);
    $api_key->save();
    $fingerprint = $api_key->key;

    // Edit form, key field left empty: same key.
    $this->submitEditForm('edited', ['label' => 'Renamed', 'key' => '']);
    $this->assertSame('Renamed', ApiKey::load('edited')->label());
    $this->assertSame($fingerprint, ApiKey::load('edited')->key);
    $this->assertTrue(ApiKey::load('edited')->matchesKey($key));

    // A new key typed in: it replaces the old one.
    $new = bin2hex(random_bytes(16));
    $this->submitEditForm('edited', ['label' => 'Renamed', 'key' => $new]);
    $this->assertTrue(ApiKey::load('edited')->matchesKey($new));
    $this->assertFalse(ApiKey::load('edited')->matchesKey($key));

    // Surrounding spaces are not part of the key: a header cannot carry them.
    $spaced = bin2hex(random_bytes(16));
    $this->submitEditForm('edited', ['label' => 'Renamed', 'key' => "  $spaced \t"]);
    $this->assertTrue(ApiKey::load('edited')->matchesKey($spaced));
    $this->assertSame(ApiKey::hashKey($spaced), ApiKey::load('edited')->key);
    // Spaces only: the key is kept, like an empty field.
    $this->submitEditForm('edited', ['label' => 'Renamed', 'key' => '   ']);
    $this->assertTrue(ApiKey::load('edited')->matchesKey($spaced));
    $new = $spaced;

    // A short key is refused, even padded: its fingerprint could be reversed.
    $padded = str_pad('short-key', 40, ' ', STR_PAD_BOTH);
    $form_state = $this->submitEditForm('edited', ['label' => 'Renamed', 'key' => $padded], FALSE);
    $this->assertArrayHasKey('key', $form_state->getErrors());
    $this->assertTrue(ApiKey::load('edited')->matchesKey($new), 'Key unchanged.');

    // A short key is refused: its fingerprint could be reversed.
    $form_state = $this->submitEditForm('edited', ['label' => 'Renamed', 'key' => 'short-key'], FALSE);
    $this->assertArrayHasKey('key', $form_state->getErrors());
    $this->assertTrue(ApiKey::load('edited')->matchesKey($new), 'Key unchanged.');

    // The edit form never shows the stored value.
    $form = $this->container->get('entity.form_builder')->getForm(ApiKey::load('edited'), 'edit');
    $this->assertSame('', $form['key']['#default_value']);
  }

  /**
   * The creation form refuses a key made of spaces only.
   */
  public function testCreateWithBlankKey(): void {
    $form_object = $this->container->get('entity_type.manager')->getFormObject('api_key', 'add');
    $form_object->setEntity(ApiKey::create());
    $form_state = (new FormState())->setValues([
      'label' => 'Blank',
      'id' => 'blank',
      'key' => '    ',
      'user_uuid' => NULL,
      'op' => 'Save',
    ]);
    $this->container->get('form_builder')->submitForm($form_object, $form_state);
    $this->assertArrayHasKey('key', $form_state->getErrors());
    $this->assertNull(ApiKey::load('blank'));
  }

  /**
   * Submits the edit form of an API key.
   */
  protected function submitEditForm(string $id, array $values, bool $valid = TRUE): FormState {
    $form_object = $this->container->get('entity_type.manager')->getFormObject('api_key', 'edit');
    $form_object->setEntity(ApiKey::load($id));
    $form_state = (new FormState())->setValues($values + ['id' => $id, 'user_uuid' => NULL, 'op' => 'Save']);
    $this->container->get('form_builder')->submitForm($form_object, $form_state);
    if ($valid) {
      $this->assertSame([], array_map('strval', $form_state->getErrors()));
    }
    return $form_state;
  }

  /**
   * Authenticates a request that sends the key, with the real provider.
   */
  protected function authenticate(string $key) {
    $request = Request::create('/test');
    $request->headers->set('apikey', $key);
    return $this->container->get('authentication.vactory_api_key_auth')->authenticate($request);
  }

}
