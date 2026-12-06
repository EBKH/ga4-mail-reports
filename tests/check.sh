#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
for path in private/report.ini private/ga4.json private/gemini.key storage/history.sqlite storage/preview.html .env .ftp-deploy-sync-state.json PRD_MKM_Digital_Intelligence.md; do
  git check-ignore -q "$path" || { echo "Falta exclusión de $path"; exit 1; }
done
if git ls-files -ci --exclude-standard | grep -q .; then
  echo "Hay archivos ignorados en el índice"; exit 1
fi
if git grep --cached -IlE 'AIza[[:alnum:]_-]{35}|AQ[.][[:alnum:]_.-]{30,}|BEGIN (RSA |OPENSSH )?PRIVATE KEY|"private_key_id"[[:space:]]*:' -- .; then
  echo "Revisar posibles secretos"; exit 1
fi
for file in report.php src/*.php tests/*.php; do php -l "$file"; done
php tests/run.php
python3 tests/deployment.py
