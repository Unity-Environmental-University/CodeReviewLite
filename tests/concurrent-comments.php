<?php
// Run with php tests/concurrent-comments.php. Each child simulates an independent request.
if (PHP_SAPI !== 'cli') { exit; }

$dir = sys_get_temp_dir() . '/crl-test-' . bin2hex(random_bytes(8));
if (!mkdir($dir, 0700)) { throw new RuntimeException('Cannot create test directory'); }
$id = '1234567890abcdef';
$path = "$dir/$id-comments.json";
$worker = <<<'PHP'
define('DATA_DIR', $argv[1]);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['action' => 'comment', 'id' => $argv[2], 'body' => $argv[3]];
fwrite(STDERR, "ready\n");
fgets(STDIN);
require $argv[4];
PHP;

try {
  file_put_contents("$dir/$id.json", '{"files":[{"content":"hello"}]}');
  // Include an existing large suggestion to make concurrent read/modify/write overlap.
  file_put_contents($path, json_encode([['body' => 'original', 'suggestion' => str_repeat('x', 300000)]]));
  $children = [];
  $expected = ['original'];
  foreach (range(1, 8) as $i) {
    $expected[] = "comment $i";
    $process = proc_open(
      [PHP_BINARY, '-r', $worker, $dir, $id, "comment $i", dirname(__DIR__) . '/index.php'],
      [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes
    );
    if (!$process || fgets($pipes[2]) !== "ready\n") {
      throw new RuntimeException('Could not start worker');
    }
    $children[] = [$process, $pipes];
  }
  foreach ($children as [, $pipes]) { fclose($pipes[0]); }
  $errors = '';
  foreach ($children as [$process, $pipes]) {
    $errors .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) { $errors .= 'Worker failed. '; }
  }
  $actual = array_column(json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR), 'body');
  sort($expected);
  sort($actual);
  if ($expected !== $actual || $errors !== '') {
    throw new RuntimeException('Stored ' . count($actual) . ' of ' . count($expected) . ' comments. ' . $errors);
  }
  echo "All comments preserved.\n";
} finally {
  foreach (glob("$dir/*") as $fixture) { unlink($fixture); }
  rmdir($dir);
}
