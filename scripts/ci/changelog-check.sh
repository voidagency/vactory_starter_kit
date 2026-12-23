#!/usr/bin/env bash
# Checks the form of CHANGELOG.md against RELEASING.md (Redmine #72773).
#
# - [Non publié] and the latest released section: rubrics ("### ...") known,
#   in the order of RELEASING.md, none empty.
# - No URL of a Redmine ticket: "Redmine #n".
# - Latest released section "[x.y.z] - YYYY-MM-DD": the date is the date of
#   the tag x.y.z if it exists (UTC; tagger date of an annotated tag, else
#   date of the tagged commit). On the release PR, the section is new against
#   the base branch and the tag is not there yet: the date must be today
#   (UTC). The 3.3.0 section had another date than its tag.
#
# Usage: scripts/ci/changelog-check.sh [CHANGELOG.md] [base ref]
#   base ref (e.g. origin/3.x): a section already released there, without
#   its tag in the clone, is not checked (no false warning without tags).
#   TODAY=YYYY-MM-DD overrides the date of the day (tests).
# Exit code: 0 if the form is right, 1 if something is wrong, 2 if the check
# could not run.
set -uo pipefail

file="${1:-CHANGELOG.md}"
base="${2:-}"
if [ ! -r "$file" ]; then
  echo "changelog-check: $file not readable." >&2
  exit 2
fi
today="${TODAY:-$(date -u +%Y-%m-%d)}"

problems=()

# Rubrics in the order of RELEASING.md.
order=(
  "Mise à jour des projets"
  "Problèmes connus"
  "Sécurité"
  "Changements de comportement"
  "Ajouts"
  "Correctifs"
  "Dépréciations"
  "Retraits"
  "Dépendances"
  "Interne"
)
rank() {
  local i
  for i in "${!order[@]}"; do
    if [ "${order[$i]}" = "$1" ]; then echo "$i"; return; fi
  done
  echo -1
}

# Body of the n-th "## [" section (1 = [Non publié]), heading excluded.
section_body() {
  awk -v n="$1" '/^## \[/ { i++; next } i == n { print }' "$file"
}

check_rubrics() {
  local label="$1" body="$2" last=-1 previous="" title r line empty=1
  while IFS= read -r line; do
    if [[ "$line" == "### "* ]]; then
      if [ -n "$previous" ] && [ "$empty" = 1 ]; then
        problems+=("$label: empty rubric \"$previous\"")
      fi
      title="${line#\#\#\# }"
      r="$(rank "$title")"
      if [ "$r" = -1 ]; then
        problems+=("$label: unknown rubric \"$title\" (RELEASING.md, « Changelog »)")
      elif [ "$r" -le "$last" ]; then
        problems+=("$label: rubric \"$title\" out of order (RELEASING.md: ${order[*]})")
      else
        last="$r"
      fi
      previous="$title"; empty=1
    elif [ -n "$previous" ] && [ -n "${line//[[:space:]]/}" ]; then
      empty=0
    fi
  done <<< "$body"
  if [ -n "$previous" ] && [ "$empty" = 1 ]; then
    problems+=("$label: empty rubric \"$previous\"")
  fi
}

if ! grep -q '^## \[Non publié\]' "$file"; then
  problems+=("no \"## [Non publié]\" section")
fi
check_rubrics "[Non publié]" "$(section_body 1)"

# Latest released section.
release="$(grep -m1 -E '^## \[[0-9]+\.[0-9]+\.[0-9]+\]' "$file" || true)"
if [ -n "$release" ]; then
  version="$(printf '%s' "$release" | sed -E 's/^## \[([^]]+)\].*/\1/')"
  check_rubrics "[$version]" "$(awk -v h="$release" '$0 == h { f = 1; next } /^## \[/ { f = 0 } f' "$file")"
  date="$(printf '%s' "$release" | sed -nE 's/^## \[[^]]+\] - ([0-9]{4}-[0-9]{2}-[0-9]{2})$/\1/p')"
  if [ -z "$date" ]; then
    problems+=("[$version]: heading \"## [$version] - YYYY-MM-DD\" expected, got \"$release\"")
  elif git rev-parse -q --verify "refs/tags/$version" >/dev/null 2>&1; then
    tag_date="$(TZ=UTC git for-each-ref --format='%(taggerdate:format-local:%Y-%m-%d)' "refs/tags/$version")"
    if [ -z "$tag_date" ]; then
      tag_date="$(TZ=UTC git log -1 --format=%cd --date=format-local:%Y-%m-%d "refs/tags/$version")"
    fi
    if [ "$date" != "$tag_date" ]; then
      problems+=("[$version]: date $date, tag $version of $tag_date (RELEASING.md: date of the final tag)")
    fi
  elif [ -n "$base" ] && [[ "$(git show "$base:CHANGELOG.md" 2>/dev/null)" == *"## [$version]"* ]]; then
    : # Released on the base branch, tag not fetched: nothing to compare.
  elif [ "$date" != "$today" ]; then
    problems+=("[$version]: no tag $version yet (release PR): date $date, expected today $today, the day of the tag")
  fi
fi

# Tickets as "Redmine #n", without URL.
while IFS= read -r line; do
  problems+=("Redmine URL instead of \"Redmine #n\", line $line")
done < <(grep -nE 'https?://redmine[^ )]*/issues/[0-9]+' "$file" | cut -d: -f1)

if [ ${#problems[@]} -eq 0 ]; then
  echo "changelog-check: OK."
  exit 0
fi
printf 'changelog-check: %s\n' "${problems[@]}"
exit 1
