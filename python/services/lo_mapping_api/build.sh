#!/bin/sh
set -eu

cd "$(dirname "$0")"

# Start fresh so files removed from the API don't end up in the next build.
if [ -L .aws-sam ]; then
    echo "Refusing to build through a .aws-sam symlink." >&2
    exit 1
fi
rm -rf .aws-sam/source
mkdir -p .aws-sam/source/app

# Only copy what the Lambda handler uses. Keep .env, benchmarks and admin scripts local.
cp requirements.txt .aws-sam/source/
cp app/__init__.py app/handler.py app/main.py app/config.py \
    app/auth.py app/api_keys.py app/api_key_store.py app/api_errors.py \
    app/job_routes.py app/job_models.py app/job_store.py app/batch_runner.py \
    app/mapping_service.py app/mapping_prompt.py app/mapping_response.py app/bedrock_client.py \
    .aws-sam/source/app/

# Docker Desktop on Mac can use a local socket that SAM doesn't pick up on its own.
if [ -z "${DOCKER_HOST:-}" ] && [ ! -S /var/run/docker.sock ] && [ -S "$HOME/.docker/run/docker.sock" ]; then
    export DOCKER_HOST="unix://$HOME/.docker/run/docker.sock"
fi

sam build --use-container --template-file template.yaml
