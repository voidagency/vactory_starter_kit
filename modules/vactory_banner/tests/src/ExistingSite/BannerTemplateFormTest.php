<?php

namespace Drupal\Tests\vactory_banner\ExistingSite;

use Drupal\Core\Session\AccountInterface;
use Symfony\Component\DomCrawler\Crawler;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Form of the Dynamic Field template « Banner default » (Redmine #72261).
 *
 * The template settings.yml put the options of the mobile image one level
 * too high, under the group: the description of the mobile image was lost
 * and the group got an entry « options » without type (PHP warning
 * « Undefined array key "type" » in ModalForm::buildWidgetForm()). The form
 * is opened the way the modal of the Dynamic Field opens it, over HTTP, as
 * an administrator.
 *
 * @group vactory_banner
 */
class BannerTemplateFormTest extends ExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->logInByOneTimeLink($this->createUser([], NULL, TRUE));
  }

  /**
   * The mobile image carries its description; no entry without type.
   */
  public function testMobileImageDescription(): void {
    $this->drupalGet('admin/config/modal_form', [
      'query' => [
        'field_name' => 'field_vactory_component',
        'field_bundle' => 'vactory_component',
        'entity_type_id' => 'paragraph',
        'field_id' => 'field_vactory_component0',
        'widget_id' => 'vactory_banner:default',
        'wrapper_id' => 'df-72261',
        'cardinality' => 1,
      ],
    ]);
    $session = $this->assertSession();
    $session->statusCodeEquals(200);
    // The route answers the AJAX commands that open the modal.
    $html = '';
    foreach (json_decode($this->getSession()->getPage()->getContent(), TRUE) as $command) {
      $html .= is_string($command['data'] ?? NULL) ? $command['data'] : '';
    }
    $form = new Crawler($html);
    $this->assertCount(1, $form->filter('[data-drupal-selector="edit-components-0-group-banner"]'), 'Group « Banner » in the modal.');

    // The description is inside the wrapper of the mobile image field.
    $mobile = $form->filterXPath('//*[starts-with(@data-drupal-selector, "edit-components-0-group-banner-image-mobile") and substring(@data-drupal-selector, string-length(@data-drupal-selector) - 7) = "-wrapper"]');
    $this->assertCount(1, $mobile, 'Wrapper of the mobile image field.');
    $this->assertStringContainsString('Cette image sera utiliser dans la version mobile.', $mobile->text());
    // The group has no entry without type (« Undefined array key "type" »).
    $session->responseNotContains('Undefined array key');
  }

  /**
   * Logs in over HTTP by a one-time link.
   *
   * With BASE_FRONTEND_URL set, vactory_decoupled sends the login and user
   * pages to the front: the redirect of the link is not followed.
   */
  protected function logInByOneTimeLink(AccountInterface $account): void {
    $client = $this->getSession()->getDriver()->getClient();
    $client->followRedirects(FALSE);
    $this->drupalGet(user_pass_reset_url($account) . '/login');
    $client->followRedirects(TRUE);
  }

}
