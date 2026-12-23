<?php

namespace Drupal\Tests\vactory_dynamic_field\ExistingSite;

use Drupal\Core\Url;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The "Add one more" button of the Dynamic Field modal, through AJAX.
 *
 * The button validated the whole form: with a required field of a component
 * left empty (an image not chosen yet), no component was added and the error
 * went to a wrapper absent from the modal, so nothing happened on screen
 * (Redmine #72708).
 *
 * The requests are the ones the browser sends: the modal opened by the
 * "use-ajax" link of the field widget, then the AJAX submit of the button.
 *
 * @group vactory_dynamic_field
 */
class ModalFormAddOneMoreTest extends VactoryExistingSiteBase {

  /**
   * Name of the "Add one more" button.
   */
  private const ADD_MORE = 'modal_widget_form_add_more';

  /**
   * Widget ID of the volatile widget of the test.
   *
   * @var string
   */
  private string $widgetId;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->widgetId = $this->createVolatileDf([
      'name' => 'Add one more test',
      'category' => 'Tests',
      'multiple' => TRUE,
      'enabled' => TRUE,
      'fields' => [
        'title' => [
          'type' => 'text',
          'label' => 'Title',
          'options' => ['#required' => TRUE],
        ],
        'subtitle' => [
          'type' => 'text',
          'label' => 'Subtitle',
        ],
      ],
    ], 'df_add_one_more_' . strtolower($this->randomMachineName(6)));
    $editor = $this->createUser();
    $editor->addRole('webmaster');
    $editor->save();
    $this->drupalLogin($editor);
  }

  /**
   * A component is added while a required field is empty; input is kept.
   */
  public function testAddOneMoreWithEmptyRequiredField(): void {
    [$form, $action] = $this->openModal();
    $this->assertSame(['components[0][title]'], $this->componentFields($form, 'title'));
    $this->assertSame('Stored subtitle', $form->filter('[name="components[0][subtitle]"]')->attr('value'));

    $values = $this->formValues($form);
    $values['components'][0]['subtitle'] = 'Kept subtitle';
    $commands = $this->ajaxSubmit($action, $values, self::ADD_MORE, 'Add one more');

    $html = $this->insertedHtml($commands);
    $this->assertNotNull($html, 'The modal form is replaced.');
    $rebuilt = new Crawler($html);
    $this->assertSame(['components[0][title]', 'components[1][title]'], $this->componentFields($rebuilt, 'title'));
    $this->assertSame('Kept subtitle', $rebuilt->filter('[name="components[0][subtitle]"]')->attr('value'));
    $this->assertCount(0, $rebuilt->filter('.messages--error, [role="alert"]'), 'No error shown after "Add one more".');
  }

  /**
   * The "Save template" button still refuses the empty required field.
   */
  public function testSaveStillValidatesRequiredField(): void {
    [$form, $action] = $this->openModal();
    $values = $this->formValues($form);
    $commands = $this->ajaxSubmit($action, $values, self::ADD_MORE, 'Add one more');
    $rebuilt = new Crawler($this->insertedHtml($commands) ?? '<p></p>');
    $this->assertCount(2, $this->componentFields($rebuilt, 'title'));
    // A second click, on the form now cached.
    $commands = $this->ajaxSubmit($action, $this->formValues($rebuilt), self::ADD_MORE, 'Add one more');
    $rebuilt = new Crawler($this->insertedHtml($commands) ?? '<p></p>');
    $this->assertCount(3, $this->componentFields($rebuilt, 'title'));

    $values = $this->formValues($rebuilt);
    $values['components'][0]['title'] = 'First title';
    $values['components'][1]['title'] = 'Second title';
    $commands = $this->ajaxSubmit($action, $values, 'op', 'Save template');

    $this->assertNotContains('closeDialog', array_column($commands, 'command'), 'The modal stays open.');
    $html = $this->insertedHtml($commands);
    $this->assertNotNull($html);
    $this->assertStringContainsString('Title field is required.', strip_tags($html));
  }

  /**
   * Opens the modal on one component, as the "Edit template" link does.
   *
   * @return array
   *   The form crawler and the AJAX URL of its submits.
   */
  private function openModal(): array {
    $url = Url::fromRoute('vactory_dynamic_field.open_modal_form', [], [
      'query' => [
        'field_id' => 'field_vactory_component',
        'widget_id' => $this->widgetId,
        'wrapper_id' => 'df-test-wrapper',
        'cardinality' => 1,
        '_wrapper_format' => 'drupal_ajax',
      ],
    ])->setAbsolute()->toString();
    // An existing component, its required title empty (as an image not
    // chosen yet).
    $data = json_encode([
      ['_weight' => 1, 'title' => '', 'subtitle' => 'Stored subtitle'],
    ]);
    $commands = $this->postJson($url, [
      'dialogOptions' => ['data' => $data],
      '_drupal_ajax' => '1',
    ]);
    $dialog = array_values(array_filter($commands, fn($c) => ($c['command'] ?? '') === 'openDialog'));
    $this->assertNotEmpty($dialog, 'The modal opens.');
    $form = (new Crawler($dialog[0]['data']))->filter('form.dynamic-field-modal-form');
    $this->assertCount(1, $form);
    $action = $this->getAbsoluteUrl(html_entity_decode($form->attr('action')));
    $action .= (str_contains($action, '?') ? '&' : '?') . 'ajax_form=1&_wrapper_format=drupal_ajax';
    return [$form, $action];
  }

  /**
   * Values the browser sends for a form, buttons excepted.
   */
  private function formValues(Crawler $form): array {
    $query = [];
    $form->filter('input, textarea, select')->each(function (Crawler $field) use (&$query) {
      $name = $field->attr('name');
      $type = $field->attr('type');
      if ($name === NULL || in_array($type, ['submit', 'button', 'image'], TRUE)) {
        return;
      }
      if (in_array($type, ['checkbox', 'radio'], TRUE) && $field->attr('checked') === NULL) {
        return;
      }
      $value = $field->nodeName() === 'textarea' ? $field->text() : (string) $field->attr('value');
      $query[] = rawurlencode($name) . '=' . rawurlencode($value);
    });
    parse_str(implode('&', $query), $values);
    return $values;
  }

  /**
   * Sends the AJAX submit of a button.
   */
  private function ajaxSubmit(string $action, array $values, string $button, string $label): array {
    $values['_triggering_element_name'] = $button;
    $values['_triggering_element_value'] = $label;
    $values['_drupal_ajax'] = '1';
    return $this->postJson($action, $values);
  }

  /**
   * Posts a form and returns the AJAX commands.
   */
  private function postJson(string $url, array $values): array {
    $client = $this->getSession()->getDriver()->getClient();
    $client->request('POST', $url, $values, [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    $content = $client->getResponse()->getContent();
    $this->assertSame(200, $client->getResponse()->getStatusCode(), substr($content, 0, 500));
    $commands = json_decode($content, TRUE);
    $this->assertIsArray($commands, 'AJAX commands: ' . substr($content, 0, 500));
    return $commands;
  }

  /**
   * HTML that replaces the modal form, if any.
   *
   * Without a selector, the insert command targets the wrapper of the
   * button: the modal form.
   */
  private function insertedHtml(array $commands): ?string {
    foreach ($commands as $command) {
      $selector = $command['selector'] ?? NULL;
      $targets_form = in_array($selector, [NULL, '#modal_widget_form'], TRUE);
      if (($command['command'] ?? '') === 'insert' && $targets_form) {
        return $command['data'];
      }
    }
    return NULL;
  }

  /**
   * Names of the given field of each component.
   */
  private function componentFields(Crawler $form, string $field): array {
    return $form->filter('input[name$="[' . $field . ']"]')->each(fn(Crawler $f) => $f->attr('name'));
  }

}
