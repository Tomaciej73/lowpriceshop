#!/bin/bash
set -euo pipefail

# Only append new defaults from the project's template. Never replace local values.
env_added=0
while IFS= read -r env_line || [ -n "$env_line" ]; do
    env_line="${env_line%$'\r'}"
    env_key="${env_line%%=*}"
    if [[ "$env_line" != *=* ]] || ! [[ "$env_key" =~ ^[A-Za-z_][A-Za-z0-9_]*$ ]]; then
        continue
    fi
    if ! grep -Eq "^[[:space:]]*(export[[:space:]]+)?${env_key}[[:space:]]*=" .env; then
        printf '\n%s\n' "$env_line" >>.env
        env_added=$((env_added + 1))
    fi
done <.env.example
if [ "$env_added" -gt 0 ]; then
    printf 'Uzupełniono brakujące ustawienia z szablonu .env.example: %s.\n' "$env_added"
fi
