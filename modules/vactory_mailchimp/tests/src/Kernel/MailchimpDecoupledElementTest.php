<?php

namespace Drupal\Tests\vactory_mailchimp\Kernel;

use Drupal\Core\Form\FormInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mailchimp\ClientFactory;
use Mailchimp\MailchimpAPIException;
use Mailchimp\MailchimpLists;
use Psr\Log\LoggerInterface;

/**
 * The mailchimp_decoupled element without Mailchimp access.
 *
 * The dynamic field modal builds this element for the widget
 * vactory_mailchimp:mailchimp_simple. Without Mailchimp access the
 * Mailchimp object is NULL ("Call to a member function getLists() on
 * null"); with the empty API key of the profile config, Mailchimp answers
 * 401. Either way the modal answered 500 and never closed (Redmine #72715).
 *
 * @group vactory_mailchimp
 */
class MailchimpDecoupledElementTest extends KernelTestBase implements FormInterface {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'mailchimp',
    'vactory_mailchimp',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['mailchimp']);
  }

  /**
   * No Mailchimp access (OAuth on, no token): no list, and why.
   */
  public function testElementWithoutMailchimpAccess(): void {
    $this->config('mailchimp.settings')->set('use_oauth', TRUE)->set('test_mode', FALSE)->save();
    $this->assertNull(mailchimp_get_api_object('MailchimpLists'), 'No Mailchimp access.');

    $this->assertNoListWithMessage();
  }

  /**
   * Mailchimp answers an error (here an invalid API key): logged, no list.
   *
   * With the config installed by the profile (empty API key), Mailchimp
   * answers 401. The client is replaced: no network call in the test.
   */
  public function testElementWhenMailchimpFails(): void {
    $lists = $this->createMock(MailchimpLists::class);
    $lists->method('hasApiAccess')->willReturn(TRUE);
    $lists->method('getLists')->willThrowException(new MailchimpAPIException('401: API Key Invalid'));
    $factory = $this->createMock(ClientFactory::class);
    $factory->method('getByClassNameOrNull')->willReturn($lists);
    $this->container->set('mailchimp.client_factory', $factory);
    // Built again with the replaced client factory.
    $this->container->set('mailchimp.api', NULL);
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('log')
      ->with(RfcLogLevel::ERROR, $this->stringContains('Mailchimp lists could not be loaded'));
    $this->container->get('logger.factory')->get('vactory_mailchimp')->addLogger($logger);

    $this->assertNoListWithMessage();
  }

  /**
   * The element builds with no list and says why.
   */
  protected function assertNoListWithMessage(): void {
    $form = $this->container->get('form_builder')->getForm($this);

    $this->assertSame([], $form['mailchimp_list']['id']['#options']);
    $this->assertStringContainsString('No Mailchimp list', (string) $form['mailchimp_list']['id']['#description']);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'vactory_mailchimp_decoupled_element_test';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $form['mailchimp_list'] = [
      '#type' => 'mailchimp_decoupled',
      '#title' => 'Mailchimp',
      '#required' => TRUE,
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
  }

}
