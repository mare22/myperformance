#!/usr/bin/env bash
# crypt.sh encryptString|decryptString <text>, run in a checkout whose stack is up: Laravel's own
# encrypter with this install's APP_KEY, in the app container. A text sealed by one install opens
# only where the same key is in api/.env.
set -euo pipefail
./mp compose exec -T app php -r '
  require "vendor/autoload.php";
  $app = require "bootstrap/app.php";
  $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
  echo Illuminate\Support\Facades\Crypt::{$argv[1]}($argv[2]);' -- "$1" "$2"
