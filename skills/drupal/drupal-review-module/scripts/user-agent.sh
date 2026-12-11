#!/usr/bin/env bash
# Sourced by the other scripts. Names the client in every HTTP request, so
# that Drupal.org, git.drupalcode.org, and GitHub can identify and contact it.
# Bump the version when the requests change.
export REVIEW_USER_AGENT="drupal-review-module/1.0 (+https://github.com/Pronovix/skills)"
