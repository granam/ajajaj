#!/usr/bin/env bash
set -uo pipefail

REF="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/reference"
mkdir -p "$REF"

# Shallow: we are reading current code, not history. Saves a lot of disk and time.
clone() {
	local name="$1" url="$2"
	if [ -d "$REF/$name" ]; then
		echo "  $name — already present, skipping"
		return
	fi
	echo "  $name …"
	git clone --depth 1 --quiet "$url" "$REF/$name" 2>&1 | tail -2 || echo "  !! $name FAILED"
}

echo "=== PHP cores ==="
clone sylius        https://github.com/Sylius/Sylius.git
clone shopware      https://github.com/shopware/shopware.git
clone woocommerce   https://github.com/woocommerce/woocommerce.git

echo "=== other stacks, for the ideas rather than the code ==="
clone saleor        https://github.com/saleor/saleor.git
clone medusa        https://github.com/medusajs/medusa.git
clone vendure       https://github.com/vendure-ecommerce/vendure.git
clone spree         https://github.com/spree/spree.git

# Plugins, where the interesting part is how they attach to a core they do not own.
echo "=== plugins ==="
clone bitbag-elasticsearch https://github.com/BitBagCommerce/SyliusElasticsearchPlugin.git

echo
echo "=== sizes ==="
du -sh "$REF"/* 2>/dev/null | sort -h
echo "--- total ---"
du -sh "$REF" 2>/dev/null
