# Data Access Module PHP SDK (local copy)

This is a copy of the PHP SDK from the `data-access-module-sdks` repo (`php/`), installed through a Composer path
repository. The SDK isn't published yet, and SPR's Docker build can't see sibling folders, so it lives here for now.

Once the SDK is published, replace this folder with a normal Composer dependency.

To refresh the copy after an SDK change:

```bash
rsync -a --delete --exclude vendor --exclude tests --exclude composer.lock --exclude phpunit.xml --exclude README.md \
  ../data-access-module/data-access-module-sdks/php/ packages/data-access-module-sdk/
# keep "version": "0.1.0" in packages/data-access-module-sdk/composer.json, then:
composer update hdruk/data-access-module-sdk
```
