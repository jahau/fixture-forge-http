#!/usr/bin/env sh
# Regenerates examples/woocommerce/orders.fixture.json and summary.txt from the synthetic HAR.
# The test suite (ExampleTest) and CI fail if the committed files differ.
set -eu
cd "$(dirname "$0")/.."
php bin/fixture-forge convert examples/woocommerce/orders.har --stdout \
  --config examples/woocommerce/fixture-forge.json \
  >examples/woocommerce/orders.fixture.json 2>examples/woocommerce/summary.txt
echo "Updated examples/woocommerce/"
