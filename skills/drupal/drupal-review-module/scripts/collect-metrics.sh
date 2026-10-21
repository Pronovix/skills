#!/usr/bin/env bash
set -euo pipefail

MODULE="${1:?Usage: $0 <module> <version>}"
VERSION="${2:?Usage: $0 <module> <version>}"
WORKSPACE=".drupal-review-workspaces/$MODULE-$VERSION"
DRUPALORG_CLI="php $PWD/.drupal-review-workspaces/bin/drupalorg.phar"

rm -rf "$WORKSPACE"
git clone -q "https://git.drupalcode.org/project/$MODULE.git" "$WORKSPACE"
git -C "$WORKSPACE" checkout -q "tags/$VERSION" 2>/dev/null || git -C "$WORKSPACE" checkout -q "$VERSION"

PROJECT_JSON=$(curl -fsSL "https://www.drupal.org/api-d7/node.json?field_project_machine_name=$MODULE")
PROJECT_NID=$(printf '%s' "$PROJECT_JSON" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["list"][0]["nid"] ?? "";')
printf '%s\n' "$PROJECT_JSON"
curl -fsSL "https://www.drupal.org/api-d7/node.json?type=sa&field_project=$PROJECT_NID"
printf '\n'
curl -fsSL "https://updates.drupal.org/release-history/$MODULE/current" | php -r '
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

if [ "$HAS_ISSUE_QUEUE" = "1" ]; then
  $DRUPALORG_CLI project:issues "$MODULE" --format=json
  $DRUPALORG_CLI project:issues "$MODULE" rtbc --format=json
else
  OPEN_BUGS=$(curl -sI "https://git.drupalcode.org/api/v4/projects/project%2F${MODULE}/issues?state=opened&labels=category::bug&per_page=1" | grep -i "^x-total:" | tr -d '\r\n' | awk '{print $2}' || true)
  CLOSED_BUGS=$(curl -sI "https://git.drupalcode.org/api/v4/projects/project%2F${MODULE}/issues?state=closed&labels=category::bug&per_page=1" | grep -i "^x-total:" | tr -d '\r\n' | awk '{print $2}' || true)
  OPEN_RTBC=$(curl -sI "https://git.drupalcode.org/api/v4/projects/project%2F${MODULE}/issues?state=opened&labels=state::rtbc&per_page=1" | grep -i "^x-total:" | tr -d '\r\n' | awk '{print $2}' || true)
  echo "open_bugs=${OPEN_BUGS:-0} closed_bugs=${CLOSED_BUGS:-0} open_rtbc=${OPEN_RTBC:-0}"

  curl -sS "https://git.drupalcode.org/api/graphql" \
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
