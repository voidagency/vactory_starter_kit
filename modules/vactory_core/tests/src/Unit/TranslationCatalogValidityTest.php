<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * The profile's .po translation catalogs are valid.
 *
 * An invalid catalog can fail or truncate the import of translations, and
 * msgfmt -c rejects it. Two defects are searched in every .po file of the
 * profile (translations/ and anywhere else):
 * - duplicate definitions: the same (msgctxt, msgid) defined more than once;
 * - malformed plural forms: a msgstr[N] without its msgid_plural, a
 *   msgid_plural without any msgstr[N], or another number of msgstr[N] than
 *   the nplurals of the header.
 *
 * The parser reads the catalogs as gettext does: comments and blank lines are
 * ignored, a line starting with a quote continues the previous field.
 *
 * @group vactory_core
 */
class TranslationCatalogValidityTest extends UnitTestCase {

  /**
   * Directories not searched.
   */
  private const SKIPPED_DIRECTORIES = ['.git', 'vendor', 'node_modules'];

  /**
   * Every .po file of the profile is a valid catalog.
   */
  public function testCatalogsAreValid(): void {
    $root = dirname(__DIR__, 5);
    $files = iterator_to_array($this->poFiles($root), FALSE);
    $this->assertNotEmpty($files, 'No .po file found in the profile.');
    $problems = [];
    foreach ($files as $path) {
      foreach ($this->catalogProblems($path) as $problem) {
        $problems[] = substr($path, strlen($root) + 1) . ': ' . $problem;
      }
    }
    $this->assertSame([], $problems, 'The profile .po catalogs hold duplicate definitions or malformed plural forms; fix them so msgfmt -c accepts the files.');
  }

  /**
   * Every .po file of the profile is accepted by msgfmt -c.
   *
   * The reference check named by the ticket: msgfmt -c reports duplicate
   * definitions and malformed plural forms as fatal errors. Skipped when the
   * gettext tools are not installed; testCatalogsAreValid() then still runs.
   */
  public function testMsgfmtAcceptsCatalogs(): void {
    if (!$this->msgfmtAvailable()) {
      $this->markTestSkipped('msgfmt (gettext) is not installed.');
    }
    $root = dirname(__DIR__, 5);
    $files = iterator_to_array($this->poFiles($root), FALSE);
    $this->assertNotEmpty($files, 'No .po file found in the profile.');
    $rejected = [];
    foreach ($files as $path) {
      if (!$this->msgfmtCheck($path)) {
        $rejected[] = substr($path, strlen($root) + 1);
      }
    }
    $this->assertSame([], $rejected, 'msgfmt -c rejects these catalogs; remove the duplicate definitions and fix the plural forms.');
  }

  /**
   * Whether the msgfmt binary can be run.
   */
  private function msgfmtAvailable(): bool {
    $process = proc_open(['msgfmt', '--version'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
      return FALSE;
    }
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return proc_close($process) === 0;
  }

  /**
   * Runs "msgfmt -c" on one catalog; TRUE when it is accepted.
   */
  private function msgfmtCheck(string $path): bool {
    $tmp = tempnam(sys_get_temp_dir(), 'vactory_po');
    $process = proc_open(['msgfmt', '-c', '-o', $tmp, $path], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
      return FALSE;
    }
    // Drain the pipes before closing: msgfmt writes its warnings to stderr,
    // and an unread pipe makes the child die on SIGPIPE, hiding its exit code.
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    if ($tmp !== FALSE) {
      unlink($tmp);
    }
    return $exit === 0;
  }

  /**
   * Lists the problems of one catalog: duplicates and malformed plurals.
   *
   * @return string[]
   *   One message per problem, empty when the catalog is valid.
   */
  private function catalogProblems(string $path): array {
    $problems = [];
    $seen = [];
    $declared = preg_match('/nplurals\s*=\s*(\d+)/', file_get_contents($path), $matches) ? (int) $matches[1] : 0;
    foreach ($this->parseCatalog($path) as $entry) {
      $key = $entry['ctxt'] . "\x00" . $entry['msgid'];
      if (isset($seen[$key])) {
        $problems[] = sprintf('duplicate definition of msgid %s (line %d, already at line %d)', $this->display($entry['msgid']), $entry['line'], $seen[$key]);
      }
      else {
        $seen[$key] = $entry['line'];
      }
      if ($entry['indexed'] && $entry['plural'] === NULL) {
        $problems[] = sprintf('msgstr[0] of msgid %s has no msgid_plural (line %d)', $this->display($entry['msgid']), $entry['line']);
      }
      if ($entry['plural'] !== NULL && !$entry['indexed']) {
        $problems[] = sprintf('msgid_plural of msgid %s has no msgstr[N] (line %d)', $this->display($entry['msgid']), $entry['line']);
      }
      elseif ($entry['plural'] !== NULL && $entry['forms'] !== 0 && $entry['forms'] !== $declared) {
        $problems[] = sprintf('msgid %s has %d plural forms, the header declares %d (line %d)', $this->display($entry['msgid']), $entry['forms'], $declared, $entry['line']);
      }
    }
    return $problems;
  }

  /**
   * Parses a catalog into its entries.
   *
   * Each entry has the unquoted 'ctxt' and 'msgid', the unquoted 'plural'
   * (NULL when absent), whether an indexed 'msgstr' is present ('indexed'),
   * the number of 'msgstr' ('forms', 0 when not translated: msgfmt skips
   * these too) and the 1-based 'line' of the entry's first line.
   *
   * @return array[]
   *   The entries, in file order.
   */
  private function parseCatalog(string $path): array {
    $lines = file($path, FILE_IGNORE_NEW_LINES);
    $entries = [];
    $entry = NULL;
    $field = NULL;

    foreach ($lines as $i => $line) {
      $number = $i + 1;
      if (str_starts_with($line, '#')) {
        continue;
      }
      if (trim($line) === '') {
        $entries = $this->collect($entry, $entries);
        $entry = NULL;
        $field = NULL;
        continue;
      }
      if (str_starts_with($line, 'msgctxt ')) {
        $entries = $this->collect($entry, $entries);
        $entry = $this->newEntry($number);
        $entry['raw']['ctxt'] = substr($line, 8);
        $field = 'ctxt';
        continue;
      }
      if (str_starts_with($line, 'msgid ')) {
        // A msgid line starts a new entry, unless it completes a msgctxt.
        if ($entry === NULL || !isset($entry['raw']['ctxt']) || isset($entry['raw']['msgid'])) {
          $entries = $this->collect($entry, $entries);
          $entry = $this->newEntry($number);
        }
        $entry['raw']['msgid'] = substr($line, 6);
        $field = 'msgid';
        continue;
      }
      if (str_starts_with($line, 'msgid_plural ')) {
        if ($entry !== NULL) {
          $entry['raw']['plural'] = substr($line, 13);
        }
        $field = 'plural';
        continue;
      }
      if (preg_match('/^msgstr\[(\d+)\] /', $line, $m)) {
        if ($entry !== NULL) {
          $entry['indexed'] = TRUE;
          $entry['raw']['msgstr_' . $m[1]] = substr($line, strlen($m[0]));
        }
        $field = ['msgstr', (int) $m[1]];
        continue;
      }
      if (str_starts_with($line, 'msgstr ')) {
        if ($entry !== NULL) {
          $entry['raw']['msgstr_0'] = substr($line, 7);
        }
        $field = ['msgstr', 0];
        continue;
      }
      if (str_starts_with($line, '"') && $entry !== NULL) {
        $this->appendRaw($entry, $field, $line);
      }
    }
    $entries = $this->collect($entry, $entries);
    return $entries;
  }

  /**
   * A fresh, empty entry starting at the given line.
   *
   * @return array
   *   An entry with empty raw fields.
   */
  private function newEntry(int $line): array {
    return [
      'raw' => [],
      'indexed' => FALSE,
      'line' => $line,
    ];
  }

  /**
   * Appends a continuation line to the field being read.
   */
  private function appendRaw(array &$entry, mixed $field, string $line): void {
    if ($field === 'ctxt') {
      $entry['raw']['ctxt'] = ($entry['raw']['ctxt'] ?? '') . $line;
    }
    elseif ($field === 'msgid') {
      $entry['raw']['msgid'] = ($entry['raw']['msgid'] ?? '') . $line;
    }
    elseif ($field === 'plural') {
      $entry['raw']['plural'] = ($entry['raw']['plural'] ?? '') . $line;
    }
    elseif (is_array($field)) {
      $key = 'msgstr_' . $field[1];
      $entry['raw'][$key] = ($entry['raw'][$key] ?? '') . $line;
    }
  }

  /**
   * Adds the current entry to the list when it has a msgid, unquoted.
   *
   * @return array[]
   *   The list with the entry appended, unchanged when it has no msgid.
   */
  private function collect(?array $entry, array $entries): array {
    if ($entry === NULL || !isset($entry['raw']['msgid'])) {
      return $entries;
    }
    $forms = preg_grep('/^msgstr_/', array_keys($entry['raw']));
    $entries[] = [
      'ctxt' => isset($entry['raw']['ctxt']) ? $this->unquote($entry['raw']['ctxt']) : '',
      'msgid' => $this->unquote($entry['raw']['msgid']),
      'plural' => isset($entry['raw']['plural']) ? $this->unquote($entry['raw']['plural']) : NULL,
      'indexed' => $entry['indexed'],
      'forms' => $this->unquote($entry['raw']['msgstr_0'] ?? '') === '' ? 0 : count($forms),
      'line' => $entry['line'],
    ];
    return $entries;
  }

  /**
   * Renders a msgid for a problem message, truncated.
   */
  private function display(string $msgid): string {
    if ($msgid === '') {
      return '""';
    }
    if (strlen($msgid) > 40) {
      $msgid = substr($msgid, 0, 37) . '...';
    }
    return '"' . $msgid . '"';
  }

  /**
   * Concatenates the contents of the quoted segments of a raw PO string.
   *
   * A raw field is a sequence of "..." segments, possibly split over several
   * lines; this returns their contents joined, with the PO escapes resolved,
   * which is the string itself. An escaped quote (\" ) does not end a segment.
   */
  private function unquote(string $raw): string {
    $out = '';
    $len = strlen($raw);
    $i = 0;
    while ($i < $len) {
      if ($raw[$i] !== '"') {
        // Whitespace or a newline between two segments.
        $i++;
        continue;
      }
      $i++;
      while ($i < $len && $raw[$i] !== '"') {
        if ($raw[$i] === '\\' && $i + 1 < $len) {
          $out .= $this->unescape($raw[$i + 1]);
          $i += 2;
        }
        else {
          $out .= $raw[$i];
          $i++;
        }
      }
      $i++;
    }
    return $out;
  }

  /**
   * Resolves one character of a PO escape sequence.
   */
  private function unescape(string $char): string {
    return match ($char) {
      'n' => "\n",
      't' => "\t",
      'r' => "\r",
      default => $char,
    };
  }

  /**
   * Lists the .po files of the profile.
   *
   * @return \Generator<string>
   *   Absolute paths of the .po files.
   */
  private function poFiles(string $root): \Generator {
    $directory = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
    $filter = new \RecursiveCallbackFilterIterator($directory, function (\SplFileInfo $file): bool {
      if ($file->isDir()) {
        return !in_array($file->getFilename(), self::SKIPPED_DIRECTORIES, TRUE);
      }
      return strtolower($file->getExtension()) === 'po';
    });
    foreach (new \RecursiveIteratorIterator($filter) as $file) {
      yield $file->getPathname();
    }
  }

}
