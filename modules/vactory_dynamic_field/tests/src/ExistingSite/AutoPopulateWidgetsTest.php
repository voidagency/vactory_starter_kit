<?php

namespace Drupal\Tests\vactory_dynamic_field\ExistingSite;

use Drupal\paragraphs\Entity\Paragraph;
use Drupal\Tests\vactory_dynamic_field\Traits\MissingWidgetFixtureTrait;
use weitzman\DrupalTestTraits\ExistingSiteBase;

// The CI bootstrap does not register module test namespaces.
require_once __DIR__ . '/../Traits/MissingWidgetFixtureTrait.php';

/**
 * Widgets of the profile added by the modal with "Auto populate".
 *
 * Over HTTP, as an administrator (Redmine #72715): the template is chosen in
 * the modal, "Auto populate" checked, "Next" submitted; the modal answers
 * 200. A page holding the auto-populated widget then renders its static
 * template, not the "Static template doesn't exist" alert.
 *
 * @group vactory_dynamic_field
 */
class AutoPopulateWidgetsTest extends ExistingSiteBase {

  use MissingWidgetFixtureTrait;

  /**
   * Id of the field widget the modal fills (data-dynamic-widget-id).
   */
  const FIELD_ID = 'field_vactory_component-72715';

  /**
   * Mailchimp settings before the test, restored after.
   *
   * @var array|null
   */
  protected ?array $mailchimpSettings = NULL;

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if ($this->mailchimpSettings !== NULL) {
      \Drupal::configFactory()->getEditable('mailchimp.settings')
        ->setData($this->mailchimpSettings)
        ->save();
    }
    parent::tearDown();
  }

  /**
   * Widgets of the profile that failed in the modal, with their module.
   */
  public static function widgetProvider(): array {
    return [
      'newsletter' => ['vactory_newsletter', 'newsletter_webform:newsletter'],
      'mailchimp' => ['vactory_mailchimp', 'vactory_mailchimp:mailchimp_simple'],
    ];
  }

  /**
   * The widget is added by the modal and its page renders.
   *
   * @dataProvider widgetProvider
   */
  public function testAutoPopulatedWidget(string $module, string $widget_id): void {
    if (!\Drupal::moduleHandler()->moduleExists($module)) {
      $this->markTestSkipped("$module is not enabled on this site.");
    }
    $this->withoutMailchimpAccount();
    $settings = \Drupal::configFactory()->getEditable('vactory_dynamic_field.settings');
    $auto_populate = $settings->get('auto_populate');
    $settings->set('auto_populate', TRUE)->save();
    try {
      $this->logInByOneTimeLink($this->createUser([], NULL, TRUE));
      $commands = $this->chooseWithAutoPopulate($widget_id);
      // The modal fills the field widget with the widget id and closes.
      $filled = array_filter($commands, fn($command) => ($command['command'] ?? '') === 'invoke'
        && ($command['selector'] ?? '') === '[data-dynamic-widget-id="' . static::FIELD_ID . '"]');
      $this->assertSame([[$widget_id]], array_column($filled, 'args'), 'widget_id is filled.');
    }
    finally {
      $settings->set('auto_populate', $auto_populate)->save();
    }

    // The value the modal saves with "Auto populate" (ModalForm).
    $paragraph = Paragraph::create([
      'type' => 'vactory_component',
      'field_vactory_title' => 'Auto populate ' . $widget_id,
      'field_vactory_component' => [
        'widget_id' => $widget_id,
        'widget_data' => json_encode(['auto-populate' => TRUE]),
      ],
    ]);
    $paragraph->save();
    $this->markEntityForCleanup($paragraph);
    $page = $this->createPageWithParagraphs([$paragraph]);

    $this->drupalGet($page->toUrl());
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseNotContains("Static template doesn't exist");
  }

  /**
   * Opens the modal, chooses a template, checks "Auto populate", "Next".
   *
   * As the browser does: the modal comes as an AJAX dialog; "Next" posts its
   * form by AJAX (core/misc/ajax.js).
   *
   * @return array
   *   The AJAX commands of the answer to "Next".
   */
  protected function chooseWithAutoPopulate(string $widget_id): array {
    $query = [
      'field_name' => 'field_vactory_component',
      'field_bundle' => 'vactory_component',
      'entity_type_id' => 'paragraph',
      'field_id' => static::FIELD_ID,
      'wrapper_id' => 'df-72715',
      'cardinality' => 1,
    ];
    $commands = json_decode($this->drupalGet('admin/config/modal_form', ['query' => $query]), TRUE);
    $this->assertSession()->statusCodeEquals(200);
    $dialog = array_values(array_filter($commands, fn($command) => ($command['command'] ?? '') === 'openDialog'));
    $this->assertNotEmpty($dialog, 'The modal opens.');
    $html = $dialog[0]['data'];
    $this->assertStringContainsString('value="' . $widget_id . '"', $html, 'The template is offered.');

    $hidden = [];
    preg_match_all('/<input[^>]+type="hidden"[^>]*>/', $html, $inputs);
    foreach ($inputs[0] as $input) {
      if (preg_match('/name="([^"]+)"/', $input, $name) && preg_match('/value="([^"]*)"/', $input, $value)) {
        $hidden[$name[1]] = html_entity_decode($value[1]);
      }
    }
    $url = $this->buildUrl('admin/config/modal_form', [
      'query' => $query + ['ajax_form' => 1, '_wrapper_format' => 'drupal_ajax'],
    ]);
    $this->getSession()->getDriver()->getClient()->request('POST', $url, $hidden + [
      'template' => $widget_id,
      'auto_populate' => 1,
      'op' => 'Next',
      '_triggering_element_name' => 'op',
      '_triggering_element_value' => 'Next',
    ]);
    $this->assertSession()->statusCodeEquals(200);
    return json_decode($this->getSession()->getPage()->getContent(), TRUE) ?? [];
  }

  /**
   * No Mailchimp account: no API key, as installed by the profile.
   */
  protected function withoutMailchimpAccount(): void {
    if (!\Drupal::moduleHandler()->moduleExists('mailchimp')) {
      return;
    }
    $config = \Drupal::configFactory()->getEditable('mailchimp.settings');
    $this->mailchimpSettings = $config->getRawData();
    $config->set('api_key', '')->set('test_mode', FALSE)->save();
  }

}
