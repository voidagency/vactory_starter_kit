<?php

namespace Drupal\Tests\vactory_dynamic_field\ExistingSite;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Tests\vactory_dynamic_field\Traits\MissingWidgetFixtureTrait;
use weitzman\DrupalTestTraits\ExistingSiteBase;

// The CI bootstrap does not register module test namespaces.
require_once __DIR__ . '/../Traits/MissingWidgetFixtureTrait.php';

/**
 * Edit form (VactoryDynamicWidget) of a widget whose module is not enabled.
 *
 * Over HTTP, as an administrator (Redmine #72244): the form opens without
 * error, says the widget is not found, and saving keeps the stored value.
 * A valid widget is still shown as before.
 *
 * @group vactory_dynamic_field
 */
class MissingWidgetEditFormTest extends ExistingSiteBase {

  use MissingWidgetFixtureTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->requireMissingWidgetModule();
    $admin = $this->createUser([], NULL, TRUE);
    // With BASE_FRONTEND_URL set, vactory_decoupled sends the login and user
    // pages to the front: log in by a one-time link, without following the
    // redirect.
    $client = $this->getSession()->getDriver()->getClient();
    $client->followRedirects(FALSE);
    $this->drupalGet(user_pass_reset_url($admin) . '/login');
    $client->followRedirects(TRUE);
  }

  /**
   * Content block edit form.
   */
  public function testContentBlockEditForm(): void {
    $block_content = $this->createComponentBlock(static::$missingWidget, 'Missing block');
    $before = $block_content->get('field_dynamic_block_components')->getValue();

    $this->drupalGet($block_content->toUrl('edit-form'));
    $this->assertFormOpens();
    $this->assertSession()->pageTextContains(static::$missingWidget . ' is not found');
    $this->saveForm();

    $after = $this->reload($block_content);
    $this->assertSame($before, $after->get('field_dynamic_block_components')->getValue());

    // "Edit template" opens the modal of the widget: a message, no fields.
    $this->drupalGet('admin/config/modal_form', [
      'query' => [
        'field_name' => 'field_dynamic_block_components',
        'field_bundle' => 'vactory_block_component',
        'entity_type_id' => 'block_content',
        'field_id' => 'field_dynamic_block_components0',
        'widget_id' => static::$missingWidget,
        'wrapper_id' => 'df-72244',
        'cardinality' => 1,
      ],
    ]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains(static::$missingWidget);
    $this->assertSession()->responseContains('is not found');
    $this->assertSession()->responseNotContains('Undefined array key');
  }

  /**
   * Page edit form: a valid and a missing widget in paragraphs.
   */
  public function testNodeEditForm(): void {
    $missing = $this->createComponentParagraph(static::$missingWidget, 'Missing paragraph');
    $before = $missing->get('field_vactory_component')->getValue();
    $page = $this->createPageWithParagraphs([
      $this->createComponentParagraph(static::$validWidget, 'Valid paragraph'),
      $missing,
    ]);

    $this->drupalGet($page->toUrl('edit-form'));
    $this->assertFormOpens();
    // Paragraphs are closed: open both (non-JS submit of their Edit button).
    $this->submitForm([], 'field_vactory_paragraphs_0_edit');
    $this->submitForm([], 'field_vactory_paragraphs_1_edit');
    $this->assertFormOpens();
    $this->assertSession()->pageTextContains(static::$missingWidget . ' is not found');
    // The valid widget is shown as before (name from its settings.yml).
    $this->assertSession()->pageTextContains('Banner default');
    $this->saveForm();

    $paragraph = $this->reload($page)->get('field_vactory_paragraphs')[1]->entity;
    $this->assertSame($before, $paragraph->get('field_vactory_component')->getValue());
  }

  /**
   * The current form answered 200 without PHP warning.
   */
  protected function assertFormOpens(): void {
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextNotContains('Undefined array key');
    $this->assertSession()->pageTextNotContains('Warning:');
  }

  /**
   * Saves the current form.
   */
  protected function saveForm(): void {
    $this->submitForm([], 'edit-submit');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextNotContains('Undefined array key');
  }

  /**
   * Reloads an entity from storage.
   */
  protected function reload(ContentEntityInterface $entity): ContentEntityInterface {
    $storage = \Drupal::entityTypeManager()->getStorage($entity->getEntityTypeId());
    $storage->resetCache([$entity->id()]);
    return $storage->load($entity->id());
  }

}
