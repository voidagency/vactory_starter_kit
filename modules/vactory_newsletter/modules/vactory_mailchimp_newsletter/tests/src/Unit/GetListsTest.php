<?php

namespace Drupal\Tests\vactory_mailchimp_newsletter\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests vactory_mailchimp_newsletter_get_lists() and get_lists(), deprecated.
 *
 * @group vactory_mailchimp_newsletter
 */
class GetListsTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once __DIR__ . '/../../../vactory_mailchimp_newsletter.module';
  }

  /**
   * A network error is logged and gives an empty list instead of a crash.
   */
  public function testUnreachableMailchimpGivesNoLists(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())
      ->method('error')
      ->with($this->callback(fn($message) => str_contains((string) $message, 'An exception occurred while getting Mailchimp lists')));
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);
    $container = new ContainerBuilder();
    $container->set('logger.factory', $logger_factory);
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);

    // The client builds its URL as "https://<server>.api.mailchimp.com": this
    // server prefix points it to a closed local port, so the real Mailchimp
    // client fails at once with a Guzzle ConnectException (connection
    // refused), as on a DNS failure or a timeout. The client library also
    // creates dynamic properties (deprecated since PHP 8.2): keep that noise
    // out of the test output.
    $error_level = error_reporting(E_ALL & ~E_DEPRECATED);
    try {
      $lists = vactory_mailchimp_newsletter_get_lists([
        'api_key' => 'key-us1',
        'server_prefix' => '127.0.0.1:1/',
      ]);
    }
    finally {
      error_reporting($error_level);
    }

    $this->assertSame([], $lists);
  }

  /**
   * The old name triggers a deprecation and gives the same result.
   */
  public function testDeprecatedGetLists(): void {
    // Without API key nor server prefix: no Mailchimp call.
    $infos = ['list_id' => 'list-1'];
    $deprecations = [];
    $previous = set_error_handler(static function (int $level, string $message) use (&$deprecations, &$previous) {
      if ($level === E_USER_DEPRECATED && str_contains($message, 'get_lists()')) {
        $deprecations[] = $message;
        return TRUE;
      }
      return $previous ? $previous(...func_get_args()) : FALSE;
    });
    try {
      $lists = get_lists($infos);
    }
    finally {
      restore_error_handler();
    }

    $this->assertSame(vactory_mailchimp_newsletter_get_lists($infos), $lists);
    $this->assertSame(['get_lists() is deprecated in vactory_starter_kit:3.4.2 and is removed from vactory_starter_kit:4.0.0. Use vactory_mailchimp_newsletter_get_lists() instead. See https://github.com/voidagency/vactory_starter_kit/pull/1190'], $deprecations);
  }

}
