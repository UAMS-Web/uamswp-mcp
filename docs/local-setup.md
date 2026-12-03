# Local setup from a uamshealth.com backup (Herd)

Assumes Laravel Herd with PHP 8.2+, MySQL or DBngin, WP-CLI, and the backup zip from BigScoots (pre-upgrade, WordPress 6.8.9 and ACF PRO 6.4.2). The clinical integration tests and the block-format capture both need this site.

## 0. This is a multisite

uamshealth.com is a WordPress multisite. Everything below assumes that. Read `SUBDOMAIN_INSTALL` in the backup's `wp-config.php` first: `false` means subdirectory sites (`uamshealth.test/site/`), `true` means subdomain sites (`site.uamshealth.test`). Herd resolves any `*.test` hostname, and a subdomain of a linked site is served by the same folder, so both layouts work without extra Herd configuration once the site is linked as `uamshealth`.

Multisite specifics that differ from a single site:

- Keep the `MULTISITE`, `SUBDOMAIN_INSTALL`, `PATH_CURRENT_SITE`, `SITE_ID_CURRENT_SITE`, and `BLOG_ID_CURRENT_SITE` lines from the backup. Change only `DOMAIN_CURRENT_SITE` to `uamshealth.test`.
- Search-replace must cover the network tables: `wp search-replace 'uamshealth.com' 'uamshealth.test' --all-tables --network --skip-columns=guid` (no scheme, so `wp_blogs.domain` and `wp_site.domain` are rewritten too). Then `wp site list` must show every subsite on `.test`.
- Database upgrade is `wp core update-db --network`.
- Plugins that are network-activated on production must be network-activated here: check with `wp plugin list --status=active-network` after import, and activate the MCP Adapter and `uamswp-mcp` with `--network` if Find-a-Doc is network-activated, otherwise per site with `--url=`.
- Users are network-level: after `wp user create`, run `wp super-admin add local-admin`.
- The mu-plugin in step 2 applies network-wide automatically.

## 1. Restore

```bash
mkdir -p ~/Herd/uamshealth && cd ~/Herd/uamshealth
unzip -q ~/Downloads/uamshealth.com-backup.zip -d .
# Move the WordPress root up if the zip nests it, so wp-config.php is at ~/Herd/uamshealth/
mysql -u root -e "CREATE DATABASE uamshealth_local"
mysql -u root uamshealth_local < path/to/database.sql
```

Edit `wp-config.php`: DB name, user, password, host; then add, before the "That's all" line:

```php
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'DISABLE_WP_CRON', true );   // no Press Ganey sync, no FacetWP hourly reindex
define( 'WP_AUTO_UPDATE_CORE', false );
```

Link the site in Herd (`herd link uamshealth` or the app), then:

```bash
wp search-replace 'uamshealth.com' 'uamshealth.test' --all-tables --network --skip-columns=guid
wp cache flush
wp site list
wp user create local-admin you@uams.edu --role=administrator --user_pass=local
wp super-admin add local-admin
```

## 2. Neuter outbound behavior (mu-plugin)

Create `wp-content/mu-plugins/local-guard.php`:

```php
<?php
// Local development only: no mail, no analytics, no Epic embeds, no external syncs.
add_filter( 'pre_wp_mail', '__return_false' );
add_filter( 'acf/load_value/name=google_tag_manager_id', '__return_empty_string' );
add_filter( 'acf/load_value/name=mychart_scheduling_domain', '__return_empty_string' );
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$allow = array( 'wordpress.org', 'api.wordpress.org', 'downloads.wordpress.org', 'connect.advancedcustomfields.com', 'github.com', 'objects.githubusercontent.com', 'uamshealth.test' );
	foreach ( $allow as $host ) {
		if ( false !== strpos( $url, $host ) ) {
			return $pre;
		}
	}
	return new WP_Error( 'local_guard', 'Outbound request blocked locally: ' . $url );
}, 10, 3 );
```

The HTTP guard blocks Press Ganey, PubMed, MedlinePlus, and NPPES calls while still letting core and ACF update. Loosen it if you need MedlinePlus rendering for a test.

## 3. Upgrade (rehearsal of Todd's ticket)

```bash
wp core update --version=7.0.5 && wp core update-db --network
wp plugin update advanced-custom-fields-pro   # needs the ACF license key in the DB or ACF_PRO_LICENSE
wp rewrite flush
# Match how Find-a-Doc is activated: network-wide or per site.
wp plugin list --status=active-network --fields=name
wp plugin install https://github.com/WordPress/mcp-adapter/releases/latest/download/mcp-adapter.zip --activate-network
wp core version && wp plugin list --status=active --fields=name,version
```

Run the ten regression checks from `todd-uamshealth-upgrade-ticket.md` here first; anything that breaks locally goes on Todd's ticket before he touches staging.

## 4. Install the plugin

```bash
ln -s ~/Herd/uamswp-mcp wp-content/plugins/uamswp-mcp
wp plugin activate uamswp-mcp --network      # or --url=https://uamshealth.test for the main site only
wp uamswp-mcp abilities --url=https://uamshealth.test
wp uamswp-mcp run describe-site --user=local-admin --url=https://uamshealth.test
```

Every `wp uamswp-mcp` and `wp post` command on a multisite needs `--url=` for the site you mean; the main site is `https://uamshealth.test`. Settings > UAMSWP MCP is per site (the endpoint is per site too: `https://uamshealth.test/wp-json/mcp/uamswp` for the main site, `https://uamshealth.test/<subsite>/wp-json/mcp/uamswp` or `https://<subsite>.uamshealth.test/wp-json/mcp/uamswp` for others). Tick your user on the main site, create an Application Password, then:

```bash
claude mcp add --transport http uamshealth-local https://uamshealth.test/wp-json/mcp/uamswp \
  --header "Authorization: Basic $(printf 'local-admin:xxxx xxxx xxxx xxxx xxxx xxxx' | base64)"
```

Herd's local TLS certificate must be trusted for Claude Code to connect; `herd secure uamshealth` sets it up.

## 5. Capture the block format (Phase 1 exit item)

1. In wp-admin, create a scratch page on the default template, add one UAMS CTA Bar and one UAMS Action Bar with three sections (the block requires at least three), save as draft.
2. `wp post get <id> --field=post_content > /tmp/editor-cta.html`
3. `wp uamswp-mcp run create-page --user=local-admin --input='{"title":"x","dry_run":true,"sections":[{"type":"cta","fields":{...same values...}}]}'` and compare `compiled_blocks`.
4. Adjust `Block_Compiler::flatten_into()` until they match, then save the editor markup as `tests/integration/fixtures/acf-cta.html` and assert against it.

## 6. Run the tests

```bash
cd ~/Herd/uamswp-mcp && composer install && composer setup:integration
bin/setup-local-tests.sh ~/Herd/uamshealth   # the site root from step 1; required (or set UAMSWP_MCP_SITE)
bin/run-tests.sh            # Unit suite (Pest 5), then Integration suite (PHPUnit 9.6), both on PHP 8.4
```

`bin/setup-local-tests.sh` builds `~/uamshealth-local/wp-tests` (WordPress 7.0.5 by default, database `uamswp_mcp_tests`) and links ACF PRO, Find-a-Doc, People Showcase, uams-2020 and Genesis from the site root. The site root has no default: pass the local install's WordPress root, wherever it is on this machine (for example `~/Herd/uamshealthmu/app/public`). A second argument picks another WordPress version: a full release (`7.0.5`), a minor release (`7.0`, which builds its latest patch release and is satisfied by any `7.0.x` already built), or `latest`, `nightly` or `trunk`, which rebuild on every run.

- **Rerunning** with the same version reuses the core. With a different version, the old core is moved aside to `~/uamshealth-local/wp-tests/wordpress-<old version>-<timestamp>` and the requested one is built. The final line names the version read from the built core's `wp-includes/version.php`.
- **The MCP Adapter** must be version 0.7.0 (`UAMSWP_MCP_ADAPTER_VERSION` changes it). The script links the site root's `wp-content/plugins/mcp-adapter`, or keeps an installed copy already in the test site and carries it over when the core is rebuilt. If neither is there, install [release v0.7.0](https://github.com/WordPress/mcp-adapter/releases/tag/v0.7.0) in the site root first.
- **A missing link** stops the script before any test runs. That covers an adapter that is absent or the wrong version, and any linked plugin or theme whose target does not exist. The message names each one.

### Running on WordPress 7.1 as well

The plugin's audit log takes a different path on each release: WordPress 7.1 fires `wp_ability_invoked` for every call, and `Audit_Log::on_invoked()` writes the row there; 7.0, which uamshealth.com production runs, has no such hook. The default site above is 7.0.5. To run the suite on 7.1 too, build a second test site in its own base and point `bin/run-tests.sh` at it with the same variable:

```bash
UAMSWP_MCP_TEST_BASE=~/uamshealth-local/wp-tests-7.1 bin/setup-local-tests.sh ~/Herd/uamshealth 7.1.3   # once
UAMSWP_MCP_TEST_BASE=~/uamshealth-local/wp-tests-7.1 bin/run-tests.sh                                   # WordPress 7.1.3
bin/run-tests.sh                                                                                        # WordPress 7.0.5, unchanged
```

- **The MCP Adapter.** When the site root has no `mcp-adapter`, the first setup run stops and names the path. Copy the 7.0.5 site's copy across (`cp -R ~/uamshealth-local/wp-tests/wordpress/wp-content/plugins/mcp-adapter ~/uamshealth-local/wp-tests-7.1/wordpress/wp-content/plugins/`, after removing the dangling link the run left there), then rerun setup.
- **The test library stays at 7.0.5.** Both runs use the `wp-phpunit` 7.0.5 that `tests/Integration/composer.lock` pins (#33), so the 7.1 run loads a 7.1.3 core with the 7.0.5 test library. On 7.1.3 the suite boots and gives the same results as on 7.0.5, apart from the 7.1-only test below. If a later 7.1 release needs a matching library, that is a second Composer setup and a change to what the repository pins.
- **One database.** Both sites use `uamswp_mcp_tests`, which the suite drops and rebuilds on every run. Run them one after the other, never at the same time.
- **The 7.1-only test.** `AbilitiesRegisterTest::test_invoked_attempts_end_as_one_finished_row` runs on 7.1 and skips on 7.0, naming the missing hook. The first line of each Integration run names the WordPress version it loaded.

## Data handling

The backup holds provider profiles, headshots, and stored Press Ganey review payloads (`_syndicated_api_data`). Keep it on this machine. Never commit the database, `wp-content/uploads`, or `wp-config.php` to any repository; `uamswp-mcp` is symlinked in, not copied, so the two stay separate.
