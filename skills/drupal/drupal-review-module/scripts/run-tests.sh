#!/usr/bin/env bash
set -euo pipefail

MODULE="${1:?Usage: $0 <module> <version>}"
VERSION="${2:?Usage: $0 <module> <version>}"
WORKSPACE="$PWD/.drupal-review-workspaces/$MODULE-$VERSION"
cd "$WORKSPACE"

if [ -f "$WORKSPACE/phpunit.xml.bak" ]; then
  mv -f "$WORKSPACE/phpunit.xml.bak" "$WORKSPACE/phpunit.xml"
fi

cleanup() {
  if [ -f "$WORKSPACE/phpunit.xml.bak" ]; then
    mv -f "$WORKSPACE/phpunit.xml.bak" "$WORKSPACE/phpunit.xml"
  fi
}
trap cleanup EXIT INT TERM

php -r '
$module = $argv[1];
$workspace = getcwd();
$moduleDir = "$workspace/web/modules/custom/$module";

$seams = ["Unit" => [], "Kernel" => [], "Functional" => [], "FunctionalJavascript" => []];
$counts = ["Unit" => 0, "Kernel" => 0, "Functional" => 0, "FunctionalJavascript" => 0];
foreach (array_keys($seams) as $seam) {
  $dirs = glob("$moduleDir/{,modules/*/,modules/*/*/}tests/src/$seam", GLOB_BRACE) ?: [];
  foreach ($dirs as $dir) {
    if (is_dir($dir)) {
      $seams[$seam][] = $dir;
      $counts[$seam] += count(glob("$dir/{,*/,*/*/}*Test.php", GLOB_BRACE) ?: []);
    }
  }
}
foreach (glob("$moduleDir/{,modules/*/,modules/*/*/}tests/{,*/,*/*/,*/*/*/}*Test.php", GLOB_BRACE) ?: [] as $f) {
  if (!preg_match("#/tests/src/(?:Unit|Kernel|Functional|FunctionalJavascript|Build|Traits)/#", $f)) {
    echo "MISPLACED_TEST (outside tests/src/<Seam>): " . substr($f, strlen($workspace) + 1) . "\n";
  }
}

$total = array_sum($counts);
echo sprintf(
  "SEAM_COUNTS: Unit=%d Kernel=%d Functional=%d FunctionalJavascript=%d (Total=%d)\n",
  $counts["Unit"],
  $counts["Kernel"],
  $counts["Functional"],
  $counts["FunctionalJavascript"],
  $total
);

if ($total === 0) {
  echo "TEST_RESULT: Skipped (0 tests)\n";
  echo "VERIFICATION_STATUS: No Automated Test Suite (0 tests)\n";
  exit(0);
}

$sqliteAvailable = extension_loaded("pdo_sqlite");
// A unique folder in the system temp folder: the SQLite driver writes one file
// for each test prefix next to the database file. The finally block removes it.
$sqliteDir = sys_get_temp_dir() . "/drupal-review-$module-" . bin2hex(random_bytes(8));
if ($sqliteAvailable && !mkdir($sqliteDir, 0700)) {
  fwrite(STDERR, "Cannot create the test database folder: $sqliteDir\n");
  exit(1);
}
$sqliteDb = (str_starts_with($sqliteDir, "/") ? "sqlite://localhost//" : "sqlite://localhost/") . ltrim(str_replace("\\", "/", $sqliteDir), "/") . "/test.sqlite";
$kernelCap = $sqliteAvailable
  ? "Available (pdo_sqlite via $sqliteDb)"
  : "Unavailable — pdo_sqlite extension missing";

$serverProc = null;
$baseUrl = null;
$functionalCap = "Not required (0 Functional tests)";

if ($counts["Functional"] > 0 || $counts["FunctionalJavascript"] > 0) {
  if (!$sqliteAvailable) {
    $functionalCap = "Unavailable — pdo_sqlite extension missing";
  } else {
    $sock = @stream_socket_server("tcp://127.0.0.1:0", $errno, $errstr);
    if ($sock) {
      $addr = stream_socket_get_name($sock, false);
      fclose($sock);
      $port = (int) substr(strrchr($addr, ":"), 1);
      $cmd = [PHP_BINARY, "-S", "127.0.0.1:$port", "-t", "$workspace/web", "$workspace/web/.ht.router.php"];
      $serverEnv = array_merge(getenv(), [
        "PHP_CLI_SERVER_WORKERS" => "4",
      ]);
      $serverProc = proc_open($cmd, [["pipe", "r"], ["file", "/dev/null", "w"], ["file", "/dev/null", "w"]], $pipes, $workspace, $serverEnv);
      for ($i = 0; $i < 25; $i++) {
        usleep(100000);
        $fp = @fsockopen("127.0.0.1", $port, $e1, $e2, 0.2);
        if ($fp) {
          fclose($fp);
          $baseUrl = "http://127.0.0.1:$port";
          break;
        }
      }
    }
    $functionalCap = $baseUrl
      ? "Available (ephemeral built-in HTTP server at $baseUrl, PHP_CLI_SERVER_WORKERS=4)"
      : "Unavailable — failed to start built-in HTTP server";
  }
}

$fjsCap = "Unavailable — isolated workspace uses ephemeral 127.0.0.1 HTTP server unreachable by external WebDriver";
$minkArgs = getenv("MINK_DRIVER_ARGS_WEBDRIVER") ?: "";
$fjsReady = false;
if ($baseUrl && $minkArgs && preg_match("#https?://(?:127\.0\.0\.1|localhost):(\d+)#", $minkArgs, $m)) {
  $wdStatus = @file_get_contents("http://127.0.0.1:{$m[1]}/status") ?: @file_get_contents("http://127.0.0.1:{$m[1]}/wd/hub/status") ?: "";
  if (str_contains($wdStatus, "\"ready\":true")) {
    $fjsReady = true;
    $fjsCap = "Available (local WebDriver on port {$m[1]})";
  }
}

echo "CAPABILITY_KERNEL: $kernelCap\n";
echo "CAPABILITY_FUNCTIONAL: $functionalCap\n";
echo "CAPABILITY_FUNCTIONAL_JAVASCRIPT: $fjsCap\n";

$runnableDirs = $seams["Unit"];
$unexecutedSeams = [];

if ($counts["Kernel"] > 0) {
  $sqliteAvailable ? array_push($runnableDirs, ...$seams["Kernel"]) : ($unexecutedSeams[] = "Kernel");
}
if ($counts["Functional"] > 0) {
  $baseUrl ? array_push($runnableDirs, ...$seams["Functional"]) : ($unexecutedSeams[] = "Functional");
}
if ($counts["FunctionalJavascript"] > 0) {
  $fjsReady ? array_push($runnableDirs, ...$seams["FunctionalJavascript"]) : ($unexecutedSeams[] = "FunctionalJavascript");
}

$phpunitExitCode = 0;
try {
  if ($runnableDirs) {
    if (file_exists("$workspace/phpunit.xml")) {
      copy("$workspace/phpunit.xml", "$workspace/phpunit.xml.bak");
    }
    $dom = new DOMDocument();
    $dom->load("$workspace/phpunit.xml");
    $suites = $dom->getElementsByTagName("testsuites")->item(0);
    if ($suites) {
      $suite = $dom->createElement("testsuite");
      $suite->setAttribute("name", "review");
      foreach ($runnableDirs as $dir) {
        $suite->appendChild($dom->createElement("directory", $dir));
      }
      $suites->appendChild($suite);
      $dom->save("$workspace/phpunit.xml");
    }

    $env = array_merge(getenv(), [
      "BROWSERTEST_OUTPUT_DIRECTORY" => "",
      "SIMPLETEST_DB" => $sqliteDb,
    ]);
    if ($baseUrl) {
      $env["SIMPLETEST_BASE_URL"] = $baseUrl;
    }
    $phpunitCmd = [PHP_BINARY, "$workspace/vendor/bin/phpunit", "-c", "$workspace/phpunit.xml", "--testsuite", "review"];
    $p = proc_open($phpunitCmd, [STDIN, STDOUT, STDERR], $pPipes, $workspace, $env);
    if (is_resource($p)) {
      $phpunitExitCode = proc_close($p);
    }
  }
} finally {
  if (is_resource($serverProc)) {
    proc_terminate($serverProc, 9);
    proc_close($serverProc);
  }
  if (file_exists("$workspace/phpunit.xml.bak")) {
    rename("$workspace/phpunit.xml.bak", "$workspace/phpunit.xml");
  }
  foreach (glob("$sqliteDir/*") ?: [] as $file) {
    unlink($file);
  }
  if (is_dir($sqliteDir)) {
    rmdir($sqliteDir);
  }
}

$testResult = ($phpunitExitCode === 0) ? "Passed" : "Failed (exit code $phpunitExitCode)";
echo "TEST_RESULT: $testResult\n";
echo "VERIFICATION_STATUS: " . ($unexecutedSeams ? "Incomplete Verification (" . implode(", ", $unexecutedSeams) . ")" : "Complete") . "\n";
exit($phpunitExitCode);
' "$MODULE"
