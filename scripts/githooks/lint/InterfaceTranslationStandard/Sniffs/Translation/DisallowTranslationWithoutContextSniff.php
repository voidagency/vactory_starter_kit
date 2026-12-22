<?php

namespace InterfaceTranslationStandard\Sniffs\Translation;

use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Sniffs\Sniff;

/**
 * Warns on t() without the "_FRONTEND" context in code that answers fronts.
 *
 * The fronts read their strings from the "_FRONTEND" context (/_translations
 * of vactory_decoupled). Back-office strings (forms, messages to
 * administrators) keep the default context: the rule only looks at the code
 * that answers the fronts (FRONT_PATTERNS), and is a warning that never
 * blocks the commit (Redmine #73035).
 */
class DisallowTranslationWithoutContextSniff implements Sniff {

  /**
   * Paths of code that answers the fronts.
   */
  private const FRONT_PATTERNS = [
    // Decoupled modules: router, JSON:API resources, front endpoints.
    '#(^|/)modules/([^/]+/)*[^/]*decoupled[^/]*/#',
    // JSON:API field enhancers and REST resources of any module.
    '#/src/Plugin/jsonapi/#',
    '#/src/Plugin/rest/resource/#',
  ];

  /**
   * Paths of back-office code, never warned even inside FRONT_PATTERNS.
   */
  private const BACK_OFFICE_PATTERNS = [
    '#/src/Form/#',
    '#/src/Element/#',
    '#/src/Routing/#',
    '#/src/Annotation/#',
    '#/src/Entity/#',
    '#/src/Plugin/Derivative#',
    '#/src/Plugin/Field/FieldType#',
    '#/src/Plugin/Field/FieldWidget#',
    '#/tests/#',
  ];

  /**
   * Brackets whose content is skipped when splitting the arguments.
   */
  private const OPENERS = [T_OPEN_SHORT_ARRAY, T_OPEN_SQUARE_BRACKET, T_OPEN_CURLY_BRACKET];

  /**
   * {@inheritdoc}
   */
  public function register() {
    return [T_STRING];
  }

  /**
   * {@inheritdoc}
   */
  public function process(File $phpcsFile, $stackPtr) {
    if (!$this->isFrontCode($phpcsFile->getFilename())) {
      return;
    }
    $tokens = $phpcsFile->getTokens();
    if ($tokens[$stackPtr]['content'] !== 't') {
      return;
    }
    // A call to the function t(), not a method or a declaration.
    $previous = $phpcsFile->findPrevious(T_WHITESPACE, $stackPtr - 1, NULL, TRUE);
    $not_a_call = [
      T_OBJECT_OPERATOR,
      T_NULLSAFE_OBJECT_OPERATOR,
      T_DOUBLE_COLON,
      T_FUNCTION,
      T_NS_SEPARATOR,
    ];
    if ($previous !== FALSE && in_array($tokens[$previous]['code'], $not_a_call, TRUE)) {
      return;
    }
    $open = $phpcsFile->findNext(T_WHITESPACE, $stackPtr + 1, NULL, TRUE);
    if ($open === FALSE || $tokens[$open]['code'] !== T_OPEN_PARENTHESIS || !isset($tokens[$open]['parenthesis_closer'])) {
      return;
    }
    $arguments = $this->arguments($tokens, $open, $tokens[$open]['parenthesis_closer']);
    if (!isset($arguments[2]) || !$this->hasFrontendContext($phpcsFile, $tokens, $arguments[2])) {
      $phpcsFile->addWarning($this->message(), $stackPtr, 'MissingFrontendContext');
    }
  }

  /**
   * Whether the file is code that answers the fronts.
   */
  private function isFrontCode(string $path): bool {
    $path = str_replace('\\', '/', $path);
    foreach (self::BACK_OFFICE_PATTERNS as $pattern) {
      if (preg_match($pattern, $path)) {
        return FALSE;
      }
    }
    foreach (self::FRONT_PATTERNS as $pattern) {
      if (preg_match($pattern, $path)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Token ranges [start, end] of the arguments, commas of nested code skipped.
   */
  private function arguments(array $tokens, int $open, int $close): array {
    $arguments = [];
    $start = $open + 1;
    for ($i = $open + 1; $i < $close; $i++) {
      if (isset($tokens[$i]['parenthesis_closer']) && $tokens[$i]['code'] === T_OPEN_PARENTHESIS) {
        $i = $tokens[$i]['parenthesis_closer'];
      }
      elseif (isset($tokens[$i]['bracket_closer']) && in_array($tokens[$i]['code'], self::OPENERS, TRUE)) {
        $i = $tokens[$i]['bracket_closer'];
      }
      elseif ($tokens[$i]['code'] === T_COMMA) {
        $arguments[] = [$start, $i - 1];
        $start = $i + 1;
      }
    }
    $arguments[] = [$start, $close - 1];
    return $arguments;
  }

  /**
   * Whether the options argument sets 'context' to '_FRONTEND'.
   */
  private function hasFrontendContext(File $phpcsFile, array $tokens, array $range): bool {
    [$start, $end] = $range;
    $key = $start - 1;
    while (($key = $phpcsFile->findNext(T_CONSTANT_ENCAPSED_STRING, $key + 1, $end + 1)) !== FALSE) {
      if (trim($tokens[$key]['content'], '\'"') !== 'context') {
        continue;
      }
      $value = $phpcsFile->findNext([T_WHITESPACE, T_DOUBLE_ARROW], $key + 1, $end + 1, TRUE);
      return $value !== FALSE && trim($tokens[$value]['content'], '\'"') === '_FRONTEND';
    }
    return FALSE;
  }

  /**
   * Message of the warning.
   */
  private function message(): string {
    return "t() in code that answers the fronts: use the _FRONTEND context, e.g. t('Hello world', [], ['context' => '_FRONTEND']). Ignore this warning if the string is not shown by a front; it does not block the commit.";
  }

}
