# External files from Google Drive in Media Library

## About

This repository provides the features of the WordPress plugin _External Files from Google Drive in Media Library_. The repository is used as a basis for deploying the plugin to the WordPress repository. It is not intended to run as a plugin as it is, even if that is possible for development.

## Features

* Use files from Google Drive in your media library.
* Import single files or complete folders, also with thousands of files, and synchronize them automatically.
* Export (offload) files of your media library to Google Drive, optionally sorted into folders by year and month.
* Private files: delivered via the proxy of your website, if the connection is saved for the whole website.
* Credentials of your own OAuth client via constants in your wp-config.php.
* Connection test to check the access.

## Documentation

* [Credentials via constants](docs/constants.md) ([German](docs/constants_de.md))
* [What is possible with External Files in Media Library](https://github.com/threadi/external-files-in-media-library/blob/master/docs/features.md)

## Hints

* You will need the plugin _External Files in Media Library_ to run this plugin.
* This plugin adds the official library "google-api-php-client", that is using the Apache License. This is not kompatible with the GPL License the WordPress Repository requires.

## Usage

After checkout go through the following steps:

### Using ant

1. copy _build/build.properties.dist_ to _build/build.properties_.
2. modify the build/build.properties file - note the comments in the file.
3. after that the plugin can be activated in WordPress.

## Release

### From local environment with ant

1. increase the version number in _build/build.properties_.
2. execute the following command in _build/_: `ant build`
3. after that you will find a zip file in the release directory, which could be used in WordPress to install it.

### On GitHub

1. Create a new tag with the new version number.
2. The release zip will be created by GitHub action.
3. Approve the job "Sign and publish the release" under _Actions_: it signs the zip and publishes the release.

### Signature

External Files in Media Library 7.0.0 or newer only installs and updates this extension, if the release contains a valid
signature (_.zip.sig_). The GitHub action creates it with _bin/sign-release.php_ and the private key in the secret
`EFML_SIGNING_KEY` of the environment `release`. How to create, save and change the keys is described in the
[documentation of the main plugin](https://github.com/threadi/external-files-in-media-library/blob/master/docs/release-signing.md).

To sign a zip on your own computer, e.g. for a release by hand (the version must be the tag of the release on GitHub):

`read -rs EFML_SIGNING_KEY && export EFML_SIGNING_KEY && php bin/sign-release.php <zip> <version>; unset EFML_SIGNING_KEY`

## Translations

I recommend to use [PoEdit](https://poedit.net/) to translate texts for this plugin.

### generate pot-file

Run in the main directory:

`wp i18n make-pot . languages/external-files-from-google-drive.pot --exclude=svn/`

### update translation-file

1. Open .po-file of the language in PoEdit.
2. Go to "Translate" > "Update from POT-file".
3. After this the new entries are added to the language-file.

### export translation-file

1. Open .po-file of the language in PoEdit.
2. Go to "File" > "Save".
3. Upload the generated .mo-file and the .po-file to the plugin-folder languages/

### generate optimized PHP-file

`wp i18n make-php languages`

## Check for WordPress Coding Standards

### Initialize

`composer install`

### Run

`vendor/bin/phpcs .`

### Repair

`vendor/bin/phpcbf .`

## Check for WordPress VIP Coding Standards

Hint: this check runs against the VIP-GO-platform which is not our target for this plugin. Many warnings can be ignored.

### Run

`vendor/bin/phpcs --extensions=php --ignore=*/vendor/* --standard=WordPress-VIP-Go .`

## Check PHP compatibility

`vendor/bin/phpcs -p app --standard=PHPCompatibilityWP`

## Analyze with PHPStan

`vendor/bin/phpstan analyse`

## PHP Unit tests

The tests need the plugin _External files in Media Library_ in the directory _external-files-in-media-library_ beside this plugin (like in _wp-content/plugins/_) with its dependencies installed via `composer install`. Alternatively set its path in the environment variable `EFML_PLUGIN_DIR`.

The tests do not connect to Google Drive: all requests to the Google API and all HTTP requests are answered locally.

### Initialize the test environment

`composer test-install`

### Run them

`composer test`

### Tests for multisite

`composer test-multisite`

## Check with the plugin "Plugin Check"

`wp plugin check --error-severity=7 --warning-severity=6 --include-low-severity-errors --categories=plugin_repo --format=json --slug=external-files-in-media-library .`
