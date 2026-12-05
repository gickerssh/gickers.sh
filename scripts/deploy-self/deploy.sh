#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
DEPLOY_DIR="$(git -C "$SCRIPT_DIR" rev-parse --show-toplevel 2>/dev/null || echo "$SCRIPT_DIR")"
CURRENT_TAG_FILE="$DEPLOY_DIR/.current_tag"

REF="${1:-}"
TAG="${REF#refs/tags/}"

# Ignore empty refs or non-tag refs (e.g. refs/heads/main)
if [[ -z "$TAG" || ( "$REF" == refs/* && "$REF" != refs/tags/* ) ]]; then
  exit 0
fi

CURRENT_TAG="0.0.0"
[[ -f "$CURRENT_TAG_FILE" ]] && CURRENT_TAG="$(cat "$CURRENT_TAG_FILE")"

HIGHER="$(printf '%s\n%s\n' "$CURRENT_TAG" "$TAG" | sort -V | tail -n1)"
if [[ "$HIGHER" != "$TAG" ]]; then
  echo "Tag $TAG < $CURRENT_TAG, ignoré."
  exit 0
fi

cd "$DEPLOY_DIR"
git fetch --tags --force
git checkout -f "tags/$TAG"
echo "$TAG" > "$CURRENT_TAG_FILE"

export APP_VERSION="$TAG"
DC=(docker compose)
if [[ -f ".env.docker" ]]; then
  if grep -q '^APP_VERSION=' .env.docker 2>/dev/null; then
    sed -i.bak "s|^APP_VERSION=.*|APP_VERSION=${TAG}|" .env.docker && rm -f .env.docker.bak
  else
    echo "APP_VERSION=${TAG}" >> .env.docker
  fi
  DC+=(--env-file .env.docker)
fi

"${DC[@]}" up -d --build
