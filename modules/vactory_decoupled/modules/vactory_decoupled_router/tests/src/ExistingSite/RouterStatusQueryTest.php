<?php

namespace Drupal\Tests\vactory_decoupled_router\ExistingSite;

use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * The error page keeps the front's JSON:API parameters.
 *
 * The router gives the error page as jsonapi.individual with ?routerStatus=404
 * (block visibility per status, #69487). The fronts build the node request as
 * individual . '?' . params, so the URL has two "?" and the first parameter of
 * the front is read as part of routerStatus. The request must still honour it.
 *
 * Redmine #71928.
 *
 * @group vactory_decoupled_router
 */
class RouterStatusQueryTest extends ExistingSiteBase {

  /**
   * The jsonapi.individual URL given by the router for an unknown path.
   */
  protected function errorPageIndividual(): string {
    $this->drupalGet('/api/router', ['query' => ['path' => '/router-status-query-' . $this->randomMachineName(8)]]);
    $this->assertSession()->statusCodeEquals(200);
    $data = json_decode($this->getSession()->getPage()->getContent(), TRUE);
    $this->assertSame(404, $data['status']);
    $this->assertStringEndsWith('?routerStatus=404', $data['jsonapi']['individual']);
    return $data['jsonapi']['individual'];
  }

  /**
   * Requests a URL built as the fronts do, and returns the decoded JSON.
   */
  protected function frontRequest(string $individual, string $params): array {
    $this->getSession()->visit($individual . '?' . $params);
    $this->assertSession()->statusCodeEquals(200);
    $data = json_decode($this->getSession()->getPage()->getContent(), TRUE);
    $this->assertIsArray($data['data'] ?? NULL, 'JSON:API answers the node.');
    return $data;
  }

  /**
   * The first parameter of the front ("fields") is applied.
   */
  public function testFirstParameterFieldsIsKept(): void {
    $data = $this->frontRequest($this->errorPageIndividual(), 'fields%5Bnode--vactory_page%5D=title&include=uid');
    $this->assertSame(['title'], array_keys($data['data']['attributes']));
    $this->assertNotEmpty($data['included'] ?? []);
  }

  /**
   * The first parameter of the front ("include") is applied.
   */
  public function testFirstParameterIncludeIsKept(): void {
    $data = $this->frontRequest($this->errorPageIndividual(), 'include=uid&fields%5Bnode--vactory_page%5D=title');
    $this->assertNotEmpty($data['included'] ?? [], 'The include of the front is applied.');
    $this->assertSame(['title'], array_keys($data['data']['attributes']));
  }

  /**
   * The glued element of an array parameter is merged with the others.
   *
   * With fields[a] glued to routerStatus and fields[b] well parsed, both
   * apply.
   */
  public function testGluedArrayParameterIsMerged(): void {
    $data = $this->frontRequest($this->errorPageIndividual(), 'fields%5Bnode--vactory_page%5D=title&fields%5Buser--user%5D=name&include=uid');
    $this->assertSame(['title'], array_keys($data['data']['attributes']));
    // The well-parsed element still applies: the included account carries at
    // most "name" (hidden from anonymous users), never its other fields.
    $this->assertNotEmpty($data['included'] ?? []);
    $this->assertEmpty(array_diff(array_keys($data['included'][0]['attributes'] ?? []), ['name']));
  }

  /**
   * A well-formed URL is unchanged.
   */
  public function testWellFormedQueryIsUnchanged(): void {
    $data = $this->frontRequest(
      str_replace('?routerStatus=404', '', $this->errorPageIndividual()),
      'routerStatus=404&include=uid&fields%5Bnode--vactory_page%5D=title'
    );
    $this->assertNotEmpty($data['included'] ?? []);
    $this->assertSame(['title'], array_keys($data['data']['attributes']));
  }

}
