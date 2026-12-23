<?php

namespace Drupal\Tests\vactory_decoupled_webform\ExistingSite;

use Drupal\Core\Serialization\Yaml;
use Drupal\webform\Entity\Webform;
use Symfony\Component\HttpFoundation\Request;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * The webform schema with the "q" query parameter as a string or an array.
 *
 * ?q[test]=1 fills the schema with the test values of the elements. The front
 * search sends ?q=word: InputBag::all('q') threw "Unexpected value for
 * parameter" while the schema was built (Redmine #72709).
 *
 * @group vactory_decoupled_webform
 */
class WebformQueryParameterQTest extends ExistingSiteBase {

  /**
   * The search string leaves the schema as without q; q[test] fills it.
   */
  public function testSchemaWithStringOrArrayQ(): void {
    $webform = Webform::create([
      'id' => 'test_q_' . strtolower($this->randomMachineName(8)),
      'title' => 'Q test',
      'elements' => Yaml::encode([
        'name' => [
          '#type' => 'textfield',
          '#title' => 'Name',
          '#test' => 'Test value',
        ],
      ]),
    ]);
    $webform->save();
    $this->markEntityForCleanup($webform);
    // Test values are filled for a user with test access to the webform.
    $this->setCurrentUser($this->createUser([], NULL, TRUE));

    $without = $this->schemaWithQuery($webform->id(), []);
    $this->assertNotSame('Test value', $without['name']['default_value'] ?? NULL);

    $this->assertSame($without, $this->schemaWithQuery($webform->id(), ['q' => 'word']));

    $with_test = $this->schemaWithQuery($webform->id(), ['q' => ['test' => '1']]);
    $this->assertSame('Test value', $with_test['name']['default_value'] ?? NULL);
  }

  /**
   * The schema of a webform for a request with the given query.
   */
  protected function schemaWithQuery(string $webform_id, array $query): array {
    $request_stack = \Drupal::requestStack();
    $request = Request::create('/fr/api/webform', 'GET', $query);
    $request->setSession(\Drupal::request()->getSession());
    $request_stack->push($request);
    try {
      $schema = \Drupal::service('vactory.webform.normalizer')->normalize($webform_id);
      // As the front reads it: translatable strings become strings.
      return json_decode(json_encode($schema), TRUE);
    }
    finally {
      $request_stack->pop();
      // The test mode adds a warning message.
      \Drupal::messenger()->deleteAll();
    }
  }

}
