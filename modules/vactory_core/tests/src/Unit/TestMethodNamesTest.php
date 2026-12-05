<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * Checks that the tests of the profile still load with PHPUnit 10 and 11.
 *
 * PHPUnit 10 made many methods of TestCase final (status(), result(), name()…).
 * A test class that declares a method with one of these names, even private,
 * is a fatal error as soon as the file is loaded: every phpunit command that
 * scans the profile then stops (Drupal 11 runs PHPUnit 11).
 *
 * @group vactory_core
 */
class TestMethodNamesTest extends UnitTestCase {

  /**
   * Final methods of PHPUnit\Framework\TestCase in PHPUnit 11.5.
   */
  private const FINAL_METHODS = [
    'addToAssertionCount', 'any', 'atLeast', 'atLeastOnce', 'atMost', 'count',
    'createConfiguredMock', 'createConfiguredStub', 'createMock',
    'createMockForIntersectionOfInterfaces', 'createPartialMock', 'createStub',
    'createStubForIntersectionOfInterfaces', 'createTestProxy', 'dataName',
    'dataSetAsString', 'dataSetAsStringWithData', 'dependencyInput',
    'doesNotPerformAssertions', 'exactly', 'expectException',
    'expectExceptionCode', 'expectExceptionMessage',
    'expectExceptionMessageMatches', 'expectExceptionObject',
    'expectNotToPerformAssertions', 'expectOutputRegex', 'expectOutputString',
    'expectsOutput', 'expectUserDeprecationMessage',
    'expectUserDeprecationMessageMatches', 'getActualOutputForAssertion',
    'getMockBuilder', 'getMockForAbstractClass', 'getMockForTrait',
    'getMockFromWsdl', 'getObjectForTrait', 'groups', 'hasDependencyInput',
    'hasUnexpectedOutput', 'iniSet', 'name', 'nameWithDataSet', 'never',
    'numberOfAssertionsPerformed', 'once', 'onConsecutiveCalls', 'output',
    'providedData', 'provides', 'registerComparator', 'registerFailureType',
    'registerMockObject', 'requires', 'result', 'returnArgument',
    'returnCallback', 'returnSelf', 'returnValue', 'returnValueMap', 'run',
    'runBare', 'setBackupGlobals', 'setBackupGlobalsExcludeList',
    'setBackupStaticProperties', 'setBackupStaticPropertiesExcludeList',
    'setData', 'setDependencies', 'setDependencyInput', 'setGroups',
    'setInIsolation', 'setLocale', 'setPreserveGlobalState', 'setResult',
    'setRunClassInSeparateProcess', 'setRunTestInSeparateProcess', 'size',
    'sortId', 'status', 'throwException', 'usesDataProvider',
    'valueObjectForEvents', 'wasPrepared',
  ];

  /**
   * No test class of the profile declares a final method of TestCase.
   */
  public function testNoFinalTestCaseMethodDeclared(): void {
    $profile = dirname(__DIR__, 5);
    $pattern = '/\bfunction\s+(' . implode('|', self::FINAL_METHODS) . ')\s*\(/';
    $found = [];
    $files = new \RegexIterator(
      new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($profile . '/modules', \FilesystemIterator::SKIP_DOTS)),
      '#/tests/src/.+\.php$#'
    );
    foreach ($files as $file) {
      $path = $file->getPathname();
      if (preg_match_all($pattern, file_get_contents($path), $matches)) {
        foreach ($matches[1] as $method) {
          $found[] = substr($path, strlen($profile) + 1) . ': ' . $method . '()';
        }
      }
    }
    $this->assertSame([], $found, 'These methods are final in PHPUnit 10+ TestCase: rename them.');
  }

}
