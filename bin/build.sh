#!/bin/sh
# Crea dist/lu3g-mailup.zip (cartella lu3g-mailup/ all'interno), il pacchetto che WordPress installa e aggiorna.
# Esclude i file che servono solo allo sviluppo (git, script, automazioni).
set -e
cd "$(dirname "$0")/.."
rm -rf dist && mkdir -p dist/lu3g-mailup
cp -R lu3g-mailup.php readme.txt uninstall.php includes assets dist/lu3g-mailup/
(cd dist && zip -rq lu3g-mailup.zip lu3g-mailup -x '*.DS_Store')
rm -rf dist/lu3g-mailup
echo "dist/lu3g-mailup.zip"
