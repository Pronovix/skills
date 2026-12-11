#!/usr/bin/env bash
set -euo pipefail

MODULE="${1:?Usage: $0 <module> <version>}"
VERSION="${2:?Usage: $0 <module> <version>}"
WORKSPACE=".drupal-review-workspaces/$MODULE-$VERSION"
DRUPALORG_CLI="php $PWD/.drupal-review-workspaces/bin/drupalorg.phar"
# shellcheck source=SCRIPTDIR/user-agent.sh
source "$(dirname "${BASH_SOURCE[0]}")/user-agent.sh"

rm -rf "$WORKSPACE"
git clone -q "https://git.drupalcode.org/project/$MODULE.git" "$WORKSPACE"
git -C "$WORKSPACE" checkout -q "tags/$VERSION" 2>/dev/null || git -C "$WORKSPACE" checkout -q "$VERSION"

PROJECT_JSON=$(curl -fsSL -A "$REVIEW_USER_AGENT" "https://www.drupal.org/api-d7/node.json?field_project_machine_name=$MODULE")
PROJECT_NID=$(printf '%s' "$PROJECT_JSON" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["list"][0]["nid"] ?? "";')
printf '%s\n' "$PROJECT_JSON"
curl -fsSL -A "$REVIEW_USER_AGENT" "https://www.drupal.org/api-d7/node.json?type=sa&field_project=$PROJECT_NID"
printf '\n'
curl -fsSL -A "$REVIEW_USER_AGENT" "https://updates.drupal.org/release-history/$MODULE/current" | php -r '
  $x = simplexml_load_string(stream_get_contents(STDIN));
  $pt = []; foreach ($x->terms->term ?? [] as $tm) $pt[] = "{$tm->name}={$tm->value}";
  echo "status={$x->project_status} supported={$x->supported_branches} terms=[" . implode(", ", $pt) . "]\n";
  foreach ($x->releases->release ?? [] as $r) {
    $t = []; foreach ($r->terms->term ?? [] as $tm) $t[] = (string)$tm->value;
    echo "{$r->version} (" . date("Y-m-d", (int)$r->date) . ") core={$r->core_compatibility} [" . implode(", ", $t) . "]\n";
  }
'

git -C "$WORKSPACE" log -20 --format="%h %ad | %an | %s" --date=short
git -C "$WORKSPACE" shortlog -sn HEAD

HAS_ISSUE_QUEUE=$(printf '%s' "$PROJECT_JSON" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo ($d["list"][0]["field_project_has_issue_queue"] ?? true) ? "1" : "0";')
echo "HAS_ISSUE_QUEUE=$HAS_ISSUE_QUEUE"

$DRUPALORG_CLI project:issues "$MODULE" --core="" --format=json
$DRUPALORG_CLI project:issues "$MODULE" rtbc --core="" --format=json

if [ "$HAS_ISSUE_QUEUE" = "1" ] && [ -n "$PROJECT_NID" ]; then
  php -r '
  $nid = $argv[1];
  $ctx = stream_context_create(["http" => ["header" => "User-Agent: " . getenv("REVIEW_USER_AGENT") . "\r\n"]]);
  function get_count($baseUrl, $ctx) {
    $total = 0;
    $page = 0;
    while (true) {
      $sep = (strpos($baseUrl, "?") !== false) ? "&" : "?";
      $url = $baseUrl . $sep . "limit=100&page=" . $page;
      $d = json_decode(@file_get_contents($url, false, $ctx) ?: "{}", true);
      $items = $d["list"] ?? [];
      $count = count($items);
      $total += $count;
      if ($count < 100) {
        break;
      }
      $page++;
    }
    return $total;
  }
  $openUrl = "https://www.drupal.org/api-d7/node.json?type=project_issue&field_project=$nid&field_issue_category=1&field_issue_status[value][]=1&field_issue_status[value][]=4&field_issue_status[value][]=8&field_issue_status[value][]=13&field_issue_status[value][]=14&field_issue_status[value][]=15&field_issue_status[value][]=16";
  $closedUrl = "https://www.drupal.org/api-d7/node.json?type=project_issue&field_project=$nid&field_issue_category=1&field_issue_status[value][]=2&field_issue_status[value][]=3&field_issue_status[value][]=5&field_issue_status[value][]=6&field_issue_status[value][]=7&field_issue_status[value][]=17&field_issue_status[value][]=18";
  $open = get_count($openUrl, $ctx);
  $closed = get_count($closedUrl, $ctx);
  echo "open_bugs=$open closed_bugs=$closed\n";

  $url = "https://www.drupal.org/api-d7/node.json?type=project_issue&field_project=$nid&sort=created&direction=DESC&limit=10";
  $d = json_decode(@file_get_contents($url, false, $ctx) ?: "{}", true);
  $issues = $d["list"] ?? [];
  $diffs = [];
  foreach ($issues as $iss) {
    $authorId = $iss["author"]["id"] ?? "";
    $created = (int)($iss["created"] ?? 0);
    $issueNid = $iss["nid"] ?? "";
    $commentCount = (int)($iss["comment_count"] ?? 0);
    if ($commentCount <= 1 || !$created || !$issueNid) {
      continue;
    }
    $cUrl = "https://www.drupal.org/api-d7/comment.json?node=$issueNid&limit=10";
    $cD = json_decode(@file_get_contents($cUrl, false, $ctx) ?: "{}", true);
    foreach ($cD["list"] ?? [] as $comm) {
      $cAuthId = $comm["author"]["id"] ?? "";
      $cName = strtolower($comm["name"] ?? "");
      if ($cAuthId && $cAuthId != $authorId && !in_array($cName, ["drupalbot", "project-update-bot"])) {
        $respTime = (int)($comm["created"] ?? 0);
        if ($respTime >= $created) {
          $diffs[] = round(($respTime - $created) / 86400, 1);
          break;
        }
      }
    }
  }
  sort($diffs);
  $median = count($diffs) ? $diffs[(int)(count($diffs) / 2)] : "N/A";
  echo "Recent issue first response days: [" . implode(", ", $diffs) . "] (median: $median days)\n";
  ' "$PROJECT_NID"
elif [ "$HAS_ISSUE_QUEUE" = "0" ]; then
  OPEN_BUGS=$(curl -sI -A "$REVIEW_USER_AGENT" "https://git.drupalcode.org/api/v4/projects/project%2F${MODULE}/issues?state=opened&labels=category::bug&per_page=1" | grep -i "^x-total:" | tr -d '\r\n' | awk '{print $2}' || true)
  CLOSED_BUGS=$(curl -sI -A "$REVIEW_USER_AGENT" "https://git.drupalcode.org/api/v4/projects/project%2F${MODULE}/issues?state=closed&labels=category::bug&per_page=1" | grep -i "^x-total:" | tr -d '\r\n' | awk '{print $2}' || true)
  echo "open_bugs=${OPEN_BUGS:-0} closed_bugs=${CLOSED_BUGS:-0}"

  curl -sS -A "$REVIEW_USER_AGENT" "https://git.drupalcode.org/api/graphql" \
    -H "Content-Type: application/json" \
    -d "{\"query\":\"{ project(fullPath: \\\"project/$MODULE\\\") { issues(first: 10, sort: CREATED_DESC) { nodes { iid title state createdAt author { username } notes(filter: ONLY_COMMENTS, first: 20) { nodes { author { username } createdAt body } } } } } }\"}" | php -r '
  $d = json_decode(file_get_contents("php://stdin"), true);
  $issues = $d["data"]["project"]["issues"]["nodes"] ?? [];
  $diffs = [];
  foreach ($issues as $iss) {
    $author = $iss["author"]["username"] ?? "";
    $created = strtotime($iss["createdAt"]);
    foreach ($iss["notes"]["nodes"] ?? [] as $note) {
      $n_auth = $note["author"]["username"] ?? "";
      if ($n_auth && $n_auth !== $author && !in_array($n_auth, ["drupalbot", "Project-Update-Bot"])) {
        $resp_time = strtotime($note["createdAt"]);
        if (preg_match("/posted ([0-9]{1,2} [A-Za-z]{3} [0-9]{4} at [0-9]{2}:[0-9]{2} UTC)/", $note["body"], $m)) {
          $resp_time = strtotime(str_replace(" at ", " ", $m[1]));
        }
        if ($resp_time && $created && $resp_time >= $created) {
          $diffs[] = round(($resp_time - $created) / 86400, 1);
        }
        break;
      }
    }
  }
  sort($diffs);
  $median = count($diffs) ? $diffs[(int)(count($diffs) / 2)] : "N/A";
  echo "Recent issue first response days: [" . implode(", ", $diffs) . "] (median: $median days)\n";
  '
fi
