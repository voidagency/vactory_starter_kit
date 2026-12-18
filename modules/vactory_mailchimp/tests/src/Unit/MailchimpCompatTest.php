<?php

namespace Drupal\Tests\vactory_mailchimp\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Tests\UnitTestCase;
use Drupal\vactory_mailchimp\MailchimpCompat;
use Mailchimp\MailchimpLists;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * MailchimpCompat uses mailchimp.api, or the old function without it.
 *
 * @coversDefaultClass \Drupal\vactory_mailchimp\MailchimpCompat
 * @group vactory_mailchimp
 */
class MailchimpCompatTest extends UnitTestCase {

  /**
   * With the mailchimp.api service (mailchimp 2.2.9, 3.1 and later).
   *
   * @covers ::getApiObject
   */
  public function testApiService(): void {
    $lists = $this->createMock(MailchimpLists::class);
    // \Drupal\mailchimp\ApiService is final: a stand-in records the call.
    $api = new class($lists) {

      /**
       * The class names asked for.
       *
       * @var string[]
       */
      public array $calls = [];

      public function __construct(private object $object) {
      }

      /**
       * Records the class name, returns the Mailchimp object.
       */
      public function getApiObject(string $classname): object {
        $this->calls[] = $classname;
        return $this->object;
      }

    };
    $container = new ContainerBuilder();
    $container->set('mailchimp.api', $api);
    \Drupal::setContainer($container);

    $this->assertSame($lists, MailchimpCompat::getApiObject('MailchimpLists'));
    $this->assertSame(['MailchimpLists'], $api->calls);
  }

  /**
   * Without the service (mailchimp 3.0.x, before 2.2.9): the old function.
   *
   * In its own process: the function is declared by a fixture, as the
   * mailchimp module declares it.
   *
   * @covers ::getApiObject
   */
  #[RunInSeparateProcess]
  #[PreserveGlobalState(FALSE)]
  public function testOldFunctionWithoutApiService(): void {
    require_once dirname(__DIR__, 2) . '/fixtures/mailchimp_get_api_object.php';
    \Drupal::setContainer(new ContainerBuilder());

    $this->assertEquals((object) ['classname' => 'MailchimpLists'], MailchimpCompat::getApiObject('MailchimpLists'));
  }

}
