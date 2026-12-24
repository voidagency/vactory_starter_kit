<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Tests\simple_oauth_password_grant\Kernel\AuthorizedRequestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The login of the front works when the API does not expose OAuth types.
 *
 * Redmine #73265: consumer and oauth2_token are among the entity types that
 * JSON:API no longer exposes by default. The front logs in with the password
 * grant, refreshes its token, and sends the token and the X-Consumer-ID header:
 * none of this goes through JSON:API.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class InternalOauthTypesTest extends AuthorizedRequestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'consumers',
    'file',
    'image',
    'options',
    'serialization',
    'system',
    'simple_oauth',
    'simple_oauth_test',
    'user',
    'simple_oauth_password_grant',
    'vactory_decoupled_internal_types_test',
  ];

  /**
   * Password grant, refresh, then a request with the token and the client.
   */
  public function testFrontLogin(): void {
    $entity_type_manager = $this->container->get('entity_type.manager');
    $this->assertTrue($entity_type_manager->getDefinition('consumer')->isInternal());
    $this->assertTrue($entity_type_manager->getDefinition('oauth2_token')->isInternal());

    // The account may read the route of the test, as the front reads its own.
    $this->user->addRole($this->createRole(['debug simple_oauth tokens']))->save();
    $tokens = $this->token([
      'grant_type' => 'password',
      'username' => $this->user->getAccountName(),
      'password' => $this->password,
    ]);
    $tokens = $this->token([
      'grant_type' => 'refresh_token',
      'refresh_token' => $tokens['refresh_token'],
    ]);

    $request = Request::create('/oauth/debug', 'GET', ['_format' => 'json']);
    $request->headers->set('Authorization', 'Bearer ' . $tokens['access_token']);
    $request->headers->set('X-Consumer-ID', $this->client->getClientId());
    $response = $this->httpKernel->handle($request);
    $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    $this->assertEquals($this->user->id(), json_decode((string) $response->getContent(), TRUE)['id']);

    $negotiated = $this->container->get('consumer.negotiator')->negotiateFromRequest($request);
    $this->assertSame($this->client->id(), $negotiated->id());
  }

  /**
   * Requests a token from the client of the test, returns the decoded answer.
   */
  private function token(array $parameters): array {
    $request = Request::create($this->url->toString(), 'POST', $parameters + [
      'client_id' => $this->client->getClientId(),
      'client_secret' => $this->clientSecret,
      'scope' => $this->scope,
    ]);
    $response = $this->httpKernel->handle($request);
    $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    return json_decode((string) $response->getContent(), TRUE);
  }

}
