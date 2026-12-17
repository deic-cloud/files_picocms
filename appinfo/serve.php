<?php

/**
 * Pico CMS site rendering endpoint.
 *
 * URL scheme (relative to NC webroot):
 *   remote.php/files_picocms/sites/{name}[/{path}]  → named site
 *   remote.php/files_picocms/users/{email}[/{path}]  → user public page
 *
 * Per-site config lives in _config.md at the site (or sub-directory) root.
 * The leading underscore prevents Pico from serving it as a page.
 * Frontmatter keys recognised here:
 *   access:     public (default) | private
 *   theme:      theme directory name
 *   EditLinks: yes | no
 *   title:      overrides the DB site name
 *   description: site description passed to Pico
 *   favicon:    path to favicon relative to site root (e.g. img/favicon.png)
 *
 * Access: "private" requires an active NC session. Unauthenticated visitors
 * receive HTTP 403 and see the site's content/403.md if present, or a plain
 * fallback page with a link to the NC login screen.
 */

declare(strict_types=1);

use OCA\FilesPicoCMS\Service\SiteService;
use OCP\IConfig;
use Symfony\Component\Yaml\Yaml;

// ── Load Pico and its dependencies ───────────────────────────────────────────
require_once __DIR__ . '/../3rdparty/bootstrap.php';

// ── Parse request URL ─────────────────────────────────────────────────────────

$requestUri = $_SERVER['REQUEST_URI'] ?? '';
$uriPath    = strtok($requestUri, '?') ?: '';

// Strip webroot if present (e.g. /nextcloud/remote.php/... → /remote.php/...)
$webRoot = \OC::$WEBROOT;
if ($webRoot !== '' && str_starts_with($uriPath, $webRoot)) {
	$uriPath = substr($uriPath, strlen($webRoot));
}

// $uriPath is now e.g. /remote.php/files_picocms/sites/mysite/themes/x.css,
// /remote.php/sites/mysite/… (pretty-URL remote services), or /sites/mysite/…
// (REQUEST_URI of a webserver-rewritten pretty URL).
$localPath = $uriPath;
foreach (['/remote.php/files_picocms', '/remote.php'] as $prefix) {
	if (str_starts_with($localPath, $prefix)) {
		$localPath = substr($localPath, strlen($prefix));
		break;
	}
}
// $localPath = /sites/mysite/themes/x.css  or  /users/someone@example.com

$siteName  = null;
$userEmail = null;
$sitePath  = '';

// Detect the bare-root request (the "/" landing). The rewrite leaves REQUEST_URI
// as "/" (which is why $localPath is "/" here and the site patterns miss), and it
// also sets env SD_ROOT=1 — internal rewrites prefix that with one or more
// REDIRECT_, so match any key ending in SD_ROOT rather than a fixed name.
$sdViaRoot = ($localPath === '/' || $localPath === '');
if (!$sdViaRoot) {
	foreach ($_SERVER as $k => $v) {
		if (substr($k, -7) === 'SD_ROOT' && $v === '1') {
			$sdViaRoot = true;
			break;
		}
	}
}

if (preg_match('|^/sites/([^/]+)(/.*)?$|', $localPath, $m)) {
	$siteName = urldecode($m[1]);
	$sitePath = isset($m[2]) ? ltrim($m[2], '/') : '';
} elseif (preg_match('|^/users/([^/]+)(/.*)?$|', $localPath, $m)) {
	$userEmail = urldecode($m[1]);
	$sitePath  = isset($m[2]) ? ltrim($m[2], '/') : '';
} elseif ($sdViaRoot) {
	// ScienceData landing: the bare-root rewrite (SD_ROOT=1) points "/" at the
	// welcome site, but REQUEST_URI stays "/" so the patterns above don't match.
	// Resolve the configured landing site explicitly. (Logged-in visitors are
	// redirected on to Files further below, once the session is known.)
	$siteName = (string)\OC::$server->get(\OCP\IConfig::class)->getSystemValue('files_picocms.frontpage_site', 'welcome');
	$sitePath = '';
} else {
	http_response_code(404);
	exit;
}

// REQUEST_URI is percent-encoded — decode so filesystem lookups (assets and
// the write/raw proxies) work for names with spaces or non-ASCII characters.
$sitePath = rawurldecode($sitePath);

// ── Rewrite self-probe ────────────────────────────────────────────────────────
// PrettyUrlsCheck (setup check) GETs /sites/__picocms_probe to verify the
// webserver rewrite (/sites → /remote.php/sites) actually reaches this endpoint.
// Answer with a stable marker before any lookup/auth. If the rewrite is missing
// the request never gets here — Nextcloud returns its own 404 — and the check warns.
if ($siteName === '__picocms_probe') {
	header('Content-Type: text/plain; charset=utf-8');
	header('X-Picocms-Probe: ok');
	http_response_code(200);
	echo 'files_picocms:rewrite-ok';
	exit;
}

// ── Resolve site info ─────────────────────────────────────────────────────────

/** @var SiteService $siteService */
$siteService = \OC::$server->get(SiteService::class);
/** @var IConfig $config */
$config = \OC::$server->get(IConfig::class);

// URL prefix for generated links — '' when the web server rewrites /sites
// and /users to remote.php (config: files_picocms.url_prefix; see README).
$urlPrefix = rtrim((string)$config->getSystemValue('files_picocms.url_prefix', '/remote.php'), '/');

$siteInfo = null;

if ($userEmail !== null) {
	$uid = $siteService->getUserIdFromEmail($userEmail);
	if ($uid === null) {
		http_response_code(404);
		exit;
	}
	// NOTE: the servepublicurl opt-in is checked AFTER the silo redirect below —
	// it is per-node user config and only the user's home node has it set, so
	// checking it here would 403 on the master before redirecting.
	$siteInfo = [
		'uid'  => $uid,
		'path' => '/public',
		'site' => 'Public page',
		'gid'  => '',
	];
	$baseUrl = 'https://' . $_SERVER['HTTP_HOST'] . $webRoot . $urlPrefix . '/users/' . urlencode($userEmail);
} else {
	$siteInfo = $siteService->lookupSite($siteName);
	if ($siteInfo === null) {
		// Not in the local registry — the master holds the authoritative copy.
		// On a silo: ask the master where the site lives. On the master: our own
		// registry is authoritative, but it can go stale if a silo→master forward
		// was lost during a transient master outage — so heal by asking the silos
		// we manage, then backfill locally so future lookups resolve without a hop.
		$remote = _pico_master_lookup($config, $siteName);
		if ($remote === null) {
			$remote = _pico_silo_broadcast_lookup($config, $siteName);
			if ($remote !== null) {
				try {
					$siteService->addSite($remote['uid'], $remote['path'], $siteName, $remote['gid'] ?? '');
				} catch (\Throwable $e) {
					error_log('files_picocms heal backfill: ' . $e->getMessage());
				}
			}
		}
		if ($remote === null) {
			http_response_code(404);
			exit;
		}
		$thisBase = 'https://' . $_SERVER['HTTP_HOST'] . $webRoot;
		$target   = !empty($remote['server_url'])
			? rtrim($remote['server_url'], '/')
			: rtrim((string)$config->getSystemValue('files_sharding_master_url', ''), '/');
		if ($target !== '' && $target !== $thisBase) {
			header('Location: ' . $target . ($_SERVER['SD_LANDING_URI'] ?? $_SERVER['REQUEST_URI']));
			http_response_code(307);
			exit;
		}
		// Stale local registry (master says the site is here) — serve with the master's row.
		$siteInfo = $remote;
	}
	$baseUrl = 'https://' . $_SERVER['HTTP_HOST'] . $webRoot . $urlPrefix . '/sites/' . urlencode($siteName);
}

$uid = $siteInfo['uid'];

// ── files_sharding: master redirects to the silo hosting the site ────────────
// Only the master holds the user→silo assignment table; silos resolve foreign
// sites through _pico_master_lookup above. A site owner without an assignment
// is homed on the master itself — serve locally.

if (class_exists(\OCA\FilesSharding\Service\ShardingService::class)) {
	try {
		$shardingService = \OCP\Server::get(\OCA\FilesSharding\Service\ShardingService::class);
		if ($shardingService->isMaster()) {
			$ownerServer = $shardingService->getUserServer($uid);
			$ownerUrl    = $ownerServer ? rtrim($ownerServer->getUrl(), '/') : '';
			if ($ownerUrl !== '' && $ownerUrl !== 'https://' . $_SERVER['HTTP_HOST'] . $webRoot) {
				header('Location: ' . $ownerUrl . ($_SERVER['SD_LANDING_URI'] ?? $_SERVER['REQUEST_URI']));
				http_response_code(307);
				exit;
			}
		}
	} catch (\Throwable $e) {
		error_log('files_picocms silo redirect: ' . $e->getMessage());
	}
}

// Personal pages: the opt-in flag is enforced by the node that actually
// serves the page (per-node user config — see note at the lookup above).
if ($userEmail !== null && !$siteService->getServePublicUrl($uid)) {
	http_response_code(403);
	exit;
}

// ── Determine master login base URL ──────────────────────────────────────────

$scheme     = \OC::$server->get(\OCP\IRequest::class)->getServerProtocol();
$masterBase = rtrim((string)$config->getSystemValue('files_sharding_master_url', ''), '/');
if ($masterBase === '') {
	$masterBase = $scheme . '://' . $_SERVER['HTTP_HOST'] . $webRoot;
}

// ── Build filesystem paths ────────────────────────────────────────────────────

$dataDir = $config->getSystemValue('datadirectory', '');
if ($dataDir === '') {
	http_response_code(500);
	exit;
}

$gid = $siteInfo['gid'] ?? '';
if ($gid !== '') {
	$siteFsPath = $dataDir . '/' . $uid . '/files/.uga_grants/' . $gid . $siteInfo['path'];
} else {
	$siteFsPath = $dataDir . '/' . $uid . '/files' . $siteInfo['path'];
}

// The resolved folder must lie inside the owner's own files — a registered
// path with '..' (refused by SiteService::addSite since 1.2.33, but rows from
// before may exist) would otherwise publish other users' or the server's files.
$ownFiles = realpath($dataDir . '/' . $uid . '/files');
$realSite = realpath($siteFsPath);
if ($ownFiles === false || $realSite === false || !is_dir($realSite)
	|| ($realSite !== $ownFiles && !str_starts_with($realSite, $ownFiles . '/'))) {
	http_response_code(404);
	exit;
}

// ── Override NC's restrictive CSP with one suitable for website serving ───────
// connect-src must cover all silos (same hostname, different ports) so WebDAV
// writes from the blog JS can reach the user's home silo.
// All theme assets (CSS, JS, fonts) are bundled locally — no CDN allowances.
$cspHost = parse_url($scheme . '://' . $_SERVER['HTTP_HOST'], PHP_URL_HOST) ?: $_SERVER['HTTP_HOST'];
$sdCsp = "default-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline' 'unsafe-eval'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self' https://{$cspHost}:*; frame-ancestors 'self'";
// Sites are served on the same origin as Nextcloud: a site's JavaScript could act as a
// logged-in visitor (send requests with their session - the cookies themselves are
// HttpOnly). So only the sites of trusted owners may run scripts: system value
// files_picocms.trusted_owners (list of user IDs, or a comma-separated string). Unset =
// everyone trusted (the behaviour before). Everyone else's pages - Pico pages and raw
// .html/.svg files in the site folder alike - get no scripts and no plugins; the built-in
// themes then lose in-place editing, search and the generated table of contents, but
// render as before.
$sdTrusted = $config->getSystemValue('files_picocms.trusted_owners', []);
if (is_string($sdTrusted)) {
	$sdTrusted = array_filter(array_map('trim', explode(',', $sdTrusted)));
}
$sdTrustedSite = is_array($sdTrusted) && in_array($uid, $sdTrusted, true);
if (!$sdTrustedSite) {
	// Raw files and early answers (theme/MathJax files, images, .html/.svg in the site
	// folder): no scripts at all. Rendered pages get a nonce-based policy below.
	$sdCsp = preg_replace("/script-src [^;]*;/", "script-src 'none';", $sdCsp);
	$sdCsp .= "; object-src 'none'; base-uri 'self'";
}
header('Content-Security-Policy: ' . $sdCsp);

// ── Determine content directory ───────────────────────────────────────────────

$appDir = dirname(__DIR__);

// Use content/ subdirectory only if it exists AND has an index.md (i.e. is not just an empty leftover dir)
if (is_dir($siteFsPath . '/content') && is_file($siteFsPath . '/content/index.md')) {
	$contentDir = $siteFsPath . '/content';
} else {
	$contentDir = $siteFsPath;
}

// ── Serve theme files early (always public, even for private sites) ──────────

if (str_starts_with($sitePath, 'themes/')) {
	// Untrusted sites use the built-in themes only: never a file from the site folder.
	$themeFile = $sdTrustedSite ? $siteFsPath . '/' . $sitePath : '';
	if (strpos($sitePath, '..') !== false) {
		$themeFile = '/nonexistent';
	} elseif ($themeFile === '' || !file_exists($themeFile)) {
		$themeFile = $appDir . '/' . $sitePath;
	}
	$ext = strtolower(pathinfo($sitePath, PATHINFO_EXTENSION));
	if (file_exists($themeFile)) {
		header('Content-Type: ' . _pico_mime($ext));
		_pico_cache_headers($themeFile, 86400);
		readfile($themeFile);
	} else {
		http_response_code(404);
	}
	exit;
}

// ── Serve the bundled MathJax (shared app-level copy, never in site folders) ──

if (str_starts_with($sitePath, 'mathjax/')) {
	$mjFile = $appDir . '/3rdparty/' . $sitePath;
	$ext    = strtolower(pathinfo($sitePath, PATHINFO_EXTENSION));
	if (strpos($sitePath, '..') === false && file_exists($mjFile) && is_file($mjFile)) {
		header('Content-Type: ' . _pico_mime($ext));
		_pico_cache_headers($mjFile, 604800);
		readfile($mjFile);
	} else {
		http_response_code(404);
	}
	exit;
}

// ── Read _config.md and enforce access ───────────────────────────────────────

$siteConfig = _pico_site_config($contentDir, $sitePath);
// `access:` or `Access:` — the README writes both.
$access     = strtolower(trim((string)($siteConfig['access'] ?? $siteConfig['Access'] ?? 'public')));

if ($access === 'private') {
	// An ordinary public link (not a catalogue entry) is not the catalogue's to
	// hide: send it on to Nextcloud's share page, as an unlisted /shared/ link
	// always is. The entries' own landing pages stay private with the catalogue -
	// nothing is listed before its owner has agreed.
	$sdLandingToken = (string)(($GLOBALS['SD_LANDING'] ?? [])['token'] ?? '');
	if ($sdLandingToken !== '' && !_pico_sd_token_listed($sdLandingToken)) {
		$qs = $_GET;
		unset($qs['t']);
		header('Location: ' . rtrim($masterBase, '/') . '/index.php/s/' . rawurlencode($sdLandingToken) . ($qs !== [] ? '?' . http_build_query($qs) : ''));
		http_response_code(302);
		exit;
	}

	$loggedIn = false;
	$viewerUid = '';
	try {
		$sdSession = \OC::$server->get(\OCP\IUserSession::class);
		$loggedIn  = $sdSession->isLoggedIn();
		$viewerUid = (string)($sdSession->getUser()?->getUID() ?? '');
	} catch (\Throwable) {}

	// The owner of a catalogue entry may see its landing page while the catalogue
	// is private - their own entry only - so they can check it before agreeing to
	// the listing. Everybody else's entries stay hidden from them.
	$ownEntry = $loggedIn && $viewerUid !== '' && $sdLandingToken !== ''
		&& _pico_sd_token_owner($sdLandingToken) === $viewerUid;

	// A private site is for its owner and whoever the site folder is shared
	// with (README, "Private sites"): a login alone is not enough.
	if ($loggedIn && !$ownEntry && !_pico_site_shared_with_viewer($uid, $contentDir, $dataDir)) {
		http_response_code(403);
		header('Content-Type: text/html; charset=utf-8');
		echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>403 Forbidden</title></head>'
		   . '<body><h1>403 Forbidden</h1><p>This page is private.</p></body></html>';
		exit;
	}

	if (!$loggedIn) {
		http_response_code(403);
		if (file_exists($contentDir . '/403.md')) {
			// Render the site's own 403 page through Pico (themed)
			$_SERVER['QUERY_STRING'] = '403';
			// fall through to Pico rendering below
		} else {
			header('Content-Type: text/html; charset=utf-8');
			// Back via index.php (FrontpageController::go): a login redirected straight
			// to this remote.php page would get 412 (strict cookie withheld after SAML).
			$loginUrl = $masterBase . '/index.php/login?redirect_url=' . urlencode('/index.php/apps/files_picocms/go?to=' . rawurlencode($_SERVER['REQUEST_URI']));
			echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>403 Forbidden</title></head>'
			   . '<body><h1>403 Forbidden</h1>'
			   . '<p>This page is private. <a href="' . htmlspecialchars($loginUrl) . '">Log in</a></p>'
			   . '</body></html>';
			exit;
		}
	}
}

// ── Determine themes directory ────────────────────────────────────────────────

$hasThemes = $sdTrustedSite && is_dir($siteFsPath . '/themes');
$themesDir = $hasThemes ? $siteFsPath . '/themes/' : $appDir . '/themes/';

// ── Handle raw asset requests (themes, images, CSS, JS, etc.) ────────────────

$extension = $sitePath !== '' ? strtolower(pathinfo($sitePath, PATHINFO_EXTENSION)) : '';

// Serve image/binary/font files directly (reads only — PUT/DELETE on these
// paths must fall through to the write/delete proxies below)
$isReadRequest = in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true);
$rawExtensions = ['png', 'jpg', 'jpeg', 'gif', 'svg', 'ico', 'woff', 'woff2', 'ttf', 'eot', 'pdf', 'nb', 'mp4', 'webm'];
// Any OTHER file that exists in the site folder is served as it is too — the
// docs promise "images, PDFs, data files … served as they are", and pages
// link sound, video, data and downloads (e.g. a client profile). Pages (.md)
// and html/css/js are handled below; a missing file of another type falls
// through to Pico, so a page name with a dot in it still works.
if ($isReadRequest && $sitePath !== '' && $extension !== '' && !in_array($extension, $rawExtensions, true)
	&& !in_array($extension, ['md', 'html', 'css', 'js', 'php'], true)) {
	foreach ([$siteFsPath . '/' . $sitePath, $contentDir . '/' . $sitePath] as $candidate) {
		if (is_file($candidate) && !str_contains($sitePath, '..')) {
			$rawExtensions[] = $extension;
			break;
		}
	}
}
if ($isReadRequest && $sitePath !== '' && in_array($extension, $rawExtensions, true)) {
	$filePath = $siteFsPath . '/' . $sitePath;
	if (!file_exists($filePath)) {
		$filePath = $contentDir . '/' . $sitePath;
	}
	if (file_exists($filePath)) {
		$mime = _pico_mime($extension);
		header('Content-Type: ' . $mime);
		header('X-Content-Type-Options: nosniff');
		if ($mime === 'application/octet-stream') {
			// Not something a browser should render: offer it as a download.
			header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', basename($filePath)) . '"');
		}
		$ttl = in_array($extension, ['woff', 'woff2', 'ttf', 'eot'], true) ? 604800 : 3600;
		_pico_cache_headers($filePath, $ttl);
		readfile($filePath);
	} else {
		http_response_code(404);
	}
	exit;
}

// Serve HTML/CSS/JS if a non-Pico site (index.html present, no index.md)
if ($sitePath === '' && !file_exists($contentDir . '/index.md') && file_exists($siteFsPath . '/index.html')) {
	$_SERVER['QUERY_STRING'] = 'index.html';
}

if ($isReadRequest && in_array($extension, ['html', 'css', 'js'], true)) {
	$filePath = $siteFsPath . '/' . $sitePath;
	if (!file_exists($filePath)) {
		$filePath = $contentDir . '/' . $sitePath;
	}
	if (file_exists($filePath)) {
		header('Content-Type: ' . _pico_mime($extension));
		_pico_cache_headers($filePath, 3600);
		readfile($filePath);
	} else {
		http_response_code(404);
	}
	exit;
}

// ── Run Pico ──────────────────────────────────────────────────────────────────

// Block direct requests to _ prefixed files (e.g. _config.md — config only, not content)
if ($sitePath !== '' && substr(ltrim(basename($sitePath), '/'), 0, 1) === '_') {
	http_response_code(404);
	exit;
}

// Always give Pico the clean path — $_GET is already populated by PHP and is unaffected
if ($sitePath !== '') {
	$_SERVER['QUERY_STRING'] = $sitePath;
}

$picoConfig = [
	'base_url'          => $baseUrl,
	'base_uri'          => $webRoot . $urlPrefix . '/' . ($siteName !== null ? 'sites/' . urlencode($siteName) : 'users/' . urlencode($userEmail)),
	'content_dir'       => $contentDir,
	'rewrite_url'       => true,
	'site_title'        => $siteConfig['title'] ?? $siteInfo['site'],
	'user'              => $uid,
	'group'             => $gid,
	'pages_order_by'    => 'date',
	'pagination'        => -1,
	'pagination_limit'  => 10,
	'toc_top_txt'       => '',
];

// Merge optional _config.md keys into Pico config
if (!empty($siteConfig['theme'])) {
	$picoConfig['theme'] = $siteConfig['theme'];
}
if (!empty($siteConfig['description'])) {
	$picoConfig['description'] = $siteConfig['description'];
}
if (isset($siteConfig['EditLinks'])) {
	$picoConfig['edit_links'] = (strtolower((string)$siteConfig['EditLinks']) === 'yes');
}
// Optional per-site service backlink override: a text/html blob from the site's
// front matter ('Backlink: <a href="…">…</a>'). Themes render it where their
// layout has a natural brand slot; when unset they fall back to the standard
// wordmark (sd_brand_html → sd_home_url).
$blVal = $siteConfig['backlink'] ?? $siteConfig['Backlink'] ?? null;
if (!empty($blVal)) {
	$picoConfig['sd_backlink'] = (string)$blVal;
}
$iconVal = $siteConfig['icon'] ?? $siteConfig['Icon'] ?? null;
if (!empty($iconVal)) {
	// Nav-bar / headline icon only — it no longer doubles as the favicon; sites
	// without an explicit favicon share the service default (sd_favicon_url).
	$picoConfig['icon'] = $iconVal;
}
if (!empty($siteConfig['favicon'])) {
	$picoConfig['favicon'] = $siteConfig['favicon'];
}

// Login URL for themes (e.g. "log in" link on 403 pages)
$picoConfig['login_url']      = $masterBase . '/index.php/login?redirect_url=' . urlencode('/index.php/apps/files_picocms/go?to=' . rawurlencode($_SERVER['REQUEST_URI'])); // via index.php - see the 403 branch above
$picoConfig['original_path']  = $sitePath;
// Site folder relative to the owner's files root — used by themes to link
// into the NC Files app (e.g. the team-site Manage button).
$picoConfig['site_folder']    = $siteInfo['path'];

// --- ScienceData: login-aware nav + (landing-only) live service stats --------
// Nextcloud is already booted here, so every theme can render a context-aware
// header — "Log in" for anonymous visitors, "Your files" once logged in — and
// content pages (blog/docs/terms) stay reachable in both states. The landing
// site additionally gets self-updating service numbers so it never reads as a
// static brochure.
try {
	$sdUser = \OC::$server->get(\OCP\IUserSession::class)->getUser();
} catch (\Throwable) {
	$sdUser = null;
}
$picoConfig['sd_logged_in']    = ($sdUser !== null);
$picoConfig['sd_user_display'] = $sdUser ? $sdUser->getDisplayName() : '';
$picoConfig['sd_files_url']    = $masterBase . '/index.php/apps/files/';
$picoConfig['sd_login_url']    = $masterBase . '/index.php/login';

// Live pulse + participating institutions — computed only for the landing site
// (configurable name, default "welcome"), cached so anonymous hits never run
// these queries per request.
$sdFrontpage = (string)$config->getSystemValue('files_picocms.frontpage_site', 'welcome');

// Repository sites (minimal publishing surface): sites whose pages render the
// public catalog listing — datasets AND notebooks — with owner/date/metadata.
// Comma-separated site names in config files_picocms.repository_sites.
$sdRepoSites = array_filter(array_map('trim',
	explode(',', (string)$config->getSystemValue('files_picocms.repository_sites', 'public'))));

// Brand wordmark + service backlink — for EVERY site (the pages are standalone
// now, not iframed by the frontpage, so each needs a top-left way home).
// Brand identity stays in config (app-store-installable, no hardcoded name).
$sdBrand = trim((string)$config->getSystemValue('files_picocms.brand_name', 'Nextcloud'));
$sdBrand = $sdBrand !== '' ? $sdBrand : 'Nextcloud';
$picoConfig['sd_home_url']   = $webRoot . $urlPrefix . '/sites/' . rawurlencode($sdFrontpage) . '/';
$picoConfig['sd_brand_name'] = $sdBrand;
// Shared footer line (HTML allowed), e.g. operator + support address — set once in
// config.php (files_picocms.footer_html) and rendered by every theme that has a
// footer, so all sites carry the same footer as the frontpage.
$picoConfig['sd_footer_html'] = trim((string)$config->getSystemValue('files_picocms.footer_html', ''));
// Fallback favicon for sites that set none (config.php files_picocms.favicon, absolute
// or root-relative). Default: the frontpage theme's favicon — the same icon the
// welcome page shows — so every site of the service shares one tab icon.
$sdFavicon = trim((string)$config->getSystemValue('files_picocms.favicon', ''));
$sdNcRoot  = rtrim($scheme . '://' . $_SERVER['HTTP_HOST'] . $webRoot, '/');
if ($sdFavicon === '') {
	$sdFavicon = $sdNcRoot . \OCP\Server::get(\OCP\App\IAppManager::class)->getAppWebPath('files_picocms')
		. '/themes/frontpage/img/favicon.svg';
} elseif (str_starts_with($sdFavicon, '/')) {
	$sdFavicon = $sdNcRoot . $sdFavicon;
}
$picoConfig['sd_favicon_url'] = $sdFavicon;
// Same wordmark as the frontpage: red dot over the first lowercase "i".
$sdIp = strpos($sdBrand, 'i');
$picoConfig['sd_brand_html'] = $sdIp === false
	? htmlspecialchars($sdBrand, ENT_QUOTES)
	: htmlspecialchars(substr($sdBrand, 0, $sdIp), ENT_QUOTES)
		. '<span class="sd-i">' . "\u{0131}" . '</span>'
		. htmlspecialchars(substr($sdBrand, $sdIp + 1), ENT_QUOTES);
// Whose site is it? The service's own sites (frontpage, repository/catalog
// sites, everything owned by the content account) carry the wordmark backlink;
// user-created sites do NOT (Frederik, 2026-09-16: it is our branding on their
// page, and nobody discovers a _config.md switch). A site can opt in with
// `Backlink:` in _config.md.
$sdContentUser = trim((string)\OCP\Server::get(\OCP\IAppConfig::class)->getValueString('files_picocms', 'content_user', ''));
$sdServiceSite = ($siteName !== null && ($siteName === $sdFrontpage || in_array($siteName, $sdRepoSites, true)))
	|| ($sdContentUser !== '' && isset($uid) && $uid === $sdContentUser);
$picoConfig['sd_show_backlink'] = $sdServiceSite || !empty($blVal);
if ($siteName !== null && in_array($siteName, $sdRepoSites, true)) {
	// Top-left brand links to the WELCOME page (like on the welcome page itself),
	// not the bare root (whose handler bounces logged-in users to their files).
	$picoConfig['sd_home_url']  = $webRoot . $urlPrefix . '/sites/' . rawurlencode($sdFrontpage) . '/';
	// Where the public catalog lives (first configured catalog site; default 'public')
	$catSites = array_filter(array_map('trim', explode(',', (string)$config->getSystemValue('files_picocms.repository_sites', 'public'))));
	$picoConfig['sd_catalog_url'] = $webRoot . $urlPrefix . '/sites/' . rawurlencode($catSites !== [] ? reset($catSites) : 'public') . '/';
	// Lists show listed records only; a record page is found in all of them
	// (an unlisted record is reached by its own address).
	$sdAllCatalog = _pico_sd_catalog();
	$picoConfig['sd_catalog']   = _pico_sd_listed_only($sdAllCatalog);
	// Landing page of one record, at the record's own address: /shared/<token>
	// (its public link) or /doi/<suffix>. The web server sends both to
	// appinfo/landing.php, which passes them here in SD_LANDING; an unlisted
	// /shared/ link goes on to Nextcloud's share page.
	$landing = is_array($GLOBALS['SD_LANDING'] ?? null) ? $GLOBALS['SD_LANDING'] : null;
	if ($landing !== null) {
		$doiPrefix = '';
		try {
			$doiPrefix = strtolower(trim(\OCP\Server::get(\OCP\IAppConfig::class)->getValueString('files_publish', 'datacite.prefix', ''), '/ '));
		} catch (\Throwable) {
		}
		$token = (string)($landing['token'] ?? '');
		$doiQ  = strtolower(trim(preg_replace('#^(https?://(dx\.)?doi\.org/|doi:)#i', '', (string)($landing['doi'] ?? '')), '/ '));
		$doiFull = $doiQ === '' ? '' : (str_starts_with($doiQ, '10.') ? $doiQ : ($doiPrefix !== '' ? $doiPrefix . '/' . $doiQ : ''));
		$match = static function (array $catalog) use ($token, $doiFull): ?array {
			foreach ($catalog as $e) {
				if ($token !== '' && ($e['token'] ?? '') === $token) {
					return $e;
				}
				if ($doiFull !== '') {
					foreach (($e['meta'] ?? []) as $k => $v) {
						if (strtolower((string)$k) === 'doi'
							&& strtolower(preg_replace('#^(https?://(dx\.)?doi\.org/|doi:)#i', '', trim((string)$v))) === $doiFull) {
							return $e;
						}
					}
				}
			}
			return null;
		};
		$e = ($token !== '' || $doiFull !== '') ? $match($sdAllCatalog) : null;
		if ($e === null && ($token !== '' || $doiFull !== '')) {
			// Listed (or given a DOI) within the catalogue cache's lifetime: look again, uncached.
			try {
				$fresh = \OCP\Server::get(\OCA\FilesPicoCMS\Service\CatalogService::class)->clusterEntries();
				$e = $match($fresh);
				if ($e !== null) {
					$picoConfig['sd_catalog'] = _pico_sd_listed_only($fresh);
					$cf = \OCP\Server::get(\OCP\ICacheFactory::class);
					if ($cf->isAvailable()) {
						$cf->createDistributed('files_picocms_stats')->set('catalog', $fresh, 300);
					}
				}
			} catch (\Throwable) {
			}
		}
		if ($e !== null) {
			// The permanent address is on the master (cluster), not the node the visitor came in on.
			$landingUrl = $doiFull !== ''
				? rtrim($masterBase, '/') . '/doi/' . rawurlencode(substr($doiFull, strpos($doiFull, '/') + 1))
				: (string)$e['url'];
			$picoConfig['sd_dataset'] = _pico_sd_dataset($e, $landingUrl, $brand ?? $sdBrand);
		} elseif ($token !== '') {
			// Not in the catalogue: an ordinary public link — Nextcloud's share page.
			$qs = $_GET;
			unset($qs['t']);
			header('Location: ' . rtrim($masterBase, '/') . '/index.php/s/' . rawurlencode($token) . ($qs !== [] ? '?' . http_build_query($qs) : ''));
			http_response_code(302);
			exit;
		} else {
			$withdrawn = $doiFull !== '' ? _pico_sd_doi_record($doiFull) : null;
			if ($withdrawn !== null) {
				http_response_code(410);
				$picoConfig['sd_dataset_withdrawn'] = $withdrawn;
			} else {
				http_response_code(404);
				$picoConfig['sd_dataset_missing'] = true;
			}
		}
	}
	$picoConfig['sd_asset_ver'] = (string)(@filemtime($themesDir . 'repository/css/style.css') ?: '1');
	$picoConfig['sd_theme_static'] = $webRoot . '/apps/files_picocms/themes/repository';
	$brand = trim((string)$config->getSystemValue('files_picocms.brand_name', 'Nextcloud'));
	$brand = $brand !== '' ? $brand : 'Nextcloud';
	$picoConfig['sd_brand_name'] = $brand;
	// Same wordmark as the frontpage: red dot over the first lowercase "i".
	$ip = strpos($brand, 'i');
	$picoConfig['sd_brand_html'] = $ip === false
		? htmlspecialchars($brand, ENT_QUOTES)
		: htmlspecialchars(substr($brand, 0, $ip), ENT_QUOTES)
			. '<span class="sd-i">' . "\u{0131}" . '</span>'
			. htmlspecialchars(substr($brand, $ip + 1), ENT_QUOTES);
}
if ($siteName !== null && $siteName === $sdFrontpage) {
	// When reached via the bare-root rewrite (the web server sets SD_ROOT=1 for a
	// request to "/"), send logged-in users straight to their files; anonymous
	// visitors get the landing page. Deciding this in PHP is deliberate: NC issues
	// a session cookie to anonymous visitors too, so the web server can't tell
	// login state from cookies. Reaching /sites/welcome directly (no SD_ROOT)
	// always renders — so logged-in users can still view the landing page.
	if ($sdViaRoot && $sdUser !== null) {
		header('Location: ' . $picoConfig['sd_files_url'], true, 302);
		exit;
	}
	$picoConfig['sd_stats'] = _pico_sd_stats();
	// Public dataset catalog: folders shared with a public link whose owner opted in
	// (share attribute files_picocms:catalog_listed). Cached like the pulse; local to
	// this node for now (cross-silo master aggregation is a later step).
	$picoConfig['sd_catalog'] = _pico_sd_listed_only(_pico_sd_catalog());
	// The stats line advertises DATASETS (folders) — count them from the same
	// catalog the listing shows, so the two numbers can never disagree.
	$sdCat = array_filter(array_map('trim', explode(',', (string)$config->getSystemValue('files_picocms.repository_sites', 'public'))));
	$picoConfig['sd_catalog_url'] = $webRoot . $urlPrefix . '/sites/' . rawurlencode($sdCat !== [] ? reset($sdCat) : 'public') . '/';
	$picoConfig['sd_catalog_datasets'] = array_values(array_filter(
		$picoConfig['sd_catalog'],
		static fn ($e) => ($e['kind'] ?? '') === 'dataset'
	));
	// Notebooks (single .ipynb, or folders holding notebooks) get their own list.
	$picoConfig['sd_catalog_notebooks'] = array_values(array_filter(
		$picoConfig['sd_catalog'],
		static fn ($e) => ($e['kind'] ?? '') === 'notebook'
	));
	$picoConfig['sd_stats']['public_datasets'] = count($picoConfig['sd_catalog_datasets']);
	// Cache-bust the theme CSS/JS by its mtime so redeploys take effect without a
	// hard refresh (theme assets are served with a 1-day cache header).
	$picoConfig['sd_asset_ver'] = (string)(@filemtime($themesDir . 'frontpage/css/style.css') ?: '1');
	// Serve the theme's static assets (CSS + the background photos) from the app's
	// real path so Apache delivers them DIRECTLY — no Nextcloud bootstrap, no
	// session cookie, long cache. Going through this serve.php (a <remote> script)
	// boots NC per request and sets Set-Cookie, which is slow and defeats caching.
	$picoConfig['sd_theme_static'] = $webRoot . '/apps/files_picocms/themes/frontpage';

	// Brand identity comes from config (kept out of the app code so the app stays
	// generic / app-store-installable): files_picocms.brand_name + .brand_blurb.
	$brand = trim((string)$config->getSystemValue('files_picocms.brand_name', 'Nextcloud'));
	if ($brand === '') {
		$brand = 'Nextcloud';
	}
	$picoConfig['sd_brand_name']  = $brand;
	$picoConfig['sd_brand_blurb'] = (string)$config->getSystemValue('files_picocms.brand_blurb', '');
	// Wordmark: a red dot over the first lowercase "i" of the brand (if any),
	// using a dotless i so the font draws no dot; otherwise the plain name.
	$ip = strpos($brand, 'i');
	$picoConfig['sd_brand_html'] = $ip === false
		? htmlspecialchars($brand, ENT_QUOTES)
		: htmlspecialchars(substr($brand, 0, $ip), ENT_QUOTES)
			. '<span class="sd-i">' . "\u{0131}" . '</span>'
			. htmlspecialchars(substr($brand, $ip + 1), ENT_QUOTES);
}

// Provide request token for authenticated calls within the site (e.g. avatars)
try {
	$picoConfig['requesttoken'] = \OC::$server->get(\OCP\ISession::class)->get('requesttoken') ?? '';
} catch (\Throwable) {
	$picoConfig['requesttoken'] = '';
}

$pico = new Pico(
	$appDir . '/3rdparty/Pico',  // root dir (plugins/ etc. relative to this)
	'config/',
	'plugins/',
	$themesDir,
	$uid
);

$pico->ocOwner = $uid;
// WebDAV writes must go to this silo (where the files live), not to master.
// Using master's URL would cause cross-origin CORS failures for blogs on silos.
$pico->ocUserHomeUrl = rtrim($scheme . '://' . $_SERVER['HTTP_HOST'] . $webRoot, '/');
// picocms base URL — used by JS as the write proxy base (same-origin, no CORS).
$pico->ocCmsBase = $baseUrl;

// Grant write/edit access based on NC ownership or share permissions.
// ocPath is now site-relative (e.g. "my-post.md"), used by the picocms proxy URL.
$writeGranted = false;
$currentUid = '';
try {
	$currentUser = \OC::$server->get(\OCP\IUserSession::class)->getUser();
	$currentUid  = $currentUser ? $currentUser->getUID() : '';
	// Personalisation vars (%email% / %orcid% / %username%) — the VIEWER's own
	// details; empty for anonymous. Substituted in Pico::prepareFileContent.
	if ($currentUser !== null) {
		$pico->ocViewerEmail = (string)($currentUser->getEMailAddress() ?? '');
		$pico->ocViewerName  = (string)$currentUser->getDisplayName();
		try {
			$pico->ocViewerOrcid = (string)$config->getUserValue($currentUid, 'user_orcid', 'orcid', '');
		} catch (\Throwable) {
			$pico->ocViewerOrcid = '';
		}
	}
	if ($currentUid !== '') {
		$filesRoot       = $dataDir . '/' . $uid . '/files';
		$contentRelative = ltrim(substr($contentDir, strlen($filesRoot)), '/');
		// Editable file behind the current page: site root and directory URLs
		// map to their index.md (if one exists); page URLs map to {page}.md.
		// A directory without index.md keeps a trailing slash so themes can
		// offer "create the index page here".
		if ($sitePath === '') {
			$ocPath = file_exists($contentDir . '/index.md') ? 'index.md' : '';
		} elseif (is_dir($contentDir . '/' . $sitePath)) {
			$dirPath = rtrim($sitePath, '/');
			$ocPath  = file_exists($contentDir . '/' . $dirPath . '/index.md')
				? $dirPath . '/index.md'
				: $dirPath . '/';
		} else {
			$ocPath = $sitePath . '.md';
		}

		if ($currentUid === $uid) {
			// Site owner: full edit access
			$writeGranted = true;
			$pico->setOwnerEditMode($ocPath);
		} else {
			try {
				$rootFolder  = \OC::$server->get(\OCP\Files\IRootFolder::class);
				$siteNode    = $rootFolder->getUserFolder($uid)->get($contentRelative);
				$nodeId      = $siteNode->getId();
				$found       = false;

				// Strategy 1: local mount lookup (same silo)
				foreach ($rootFolder->getUserFolder($currentUid)->getById($nodeId) as $node) {
					$found = true;
					if ($node->isUpdateable()) {
						$writeGranted = true;
						$pico->setWriteAccess($ocPath);
					} else {
						$pico->setReadAccess($ocPath);
					}
					break;
				}

				// Strategy 2: outgoing shares from site owner (cross-silo federated shares)
				if (!$found) {
					$shareManager = \OC::$server->get(\OCP\Share\IManager::class);
					$cloudIdMgr   = \OC::$server->get(\OCP\Federation\ICloudIdManager::class);
					$groupManager = \OC::$server->get(\OCP\IGroupManager::class);
					foreach ([\OCP\Share\IShare::TYPE_REMOTE, \OCP\Share\IShare::TYPE_USER, \OCP\Share\IShare::TYPE_GROUP] as $type) {
						foreach ($shareManager->getSharesBy($uid, $type, $siteNode, false, -1) as $share) {
							$match = false;
							if ($type === \OCP\Share\IShare::TYPE_GROUP) {
								// Folder shared with a group the current user belongs to.
								$grp   = $groupManager->get($share->getSharedWith());
								$match = $grp !== null && $currentUser !== null && $grp->inGroup($currentUser);
							} else {
								try {
									$sharedUser = $cloudIdMgr->resolveCloudId($share->getSharedWith())->getUser();
								} catch (\Throwable) {
									$sharedUser = strstr($share->getSharedWith(), '@', true) ?: $share->getSharedWith();
								}
								$match = ($sharedUser === $currentUid);
							}
							if (!$match) {
								continue;
							}
							$found = true;
							if ($share->getPermissions() & \OCP\Constants::PERMISSION_UPDATE) {
								$writeGranted = true;
								$pico->setWriteAccess($ocPath);
							} else {
								$pico->setReadAccess($ocPath);
							}
							break 2;
						}
					}
				}
			} catch (\Throwable $e) {
				error_log('files_picocms share detection: ' . $e->getMessage());
			}
		}
	}
} catch (\Throwable $e) {
	error_log('files_picocms permission setup: ' . $e->getMessage());
}

// ── Write proxy (PUT) ─────────────────────────────────────────────────────────
// Handles file writes for all users (owner and shared). Writes as the site owner
// via the NC Files API, keeping the file cache current. Same-origin → no CORS.
// Markdown for page edits, plus media/document types for the theme upload button.
$putExtensions = ['md', 'png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'pdf', 'mp4', 'webm'];
if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $sitePath !== '') {
	if (!$writeGranted
		|| strpos($sitePath, '..') !== false
		|| strpos($sitePath, "\0") !== false
		|| !in_array(strtolower(pathinfo($sitePath, PATHINFO_EXTENSION)), $putExtensions, true)
	) {
		http_response_code(403);
		exit;
	}
	try {
		$filesRoot  = $dataDir . '/' . $uid . '/files';
		$relPath    = ltrim(substr($contentDir . '/' . $sitePath, strlen($filesRoot)), '/');
		$body       = (string)file_get_contents('php://input');
		$userFolder = \OC::$server->get(\OCP\Files\IRootFolder::class)->getUserFolder($uid);
		try {
			$userFolder->get($relPath)->putContent($body);
			http_response_code(200);
		} catch (\OCP\Files\NotFoundException) {
			$dirRel = ltrim(dirname($relPath), '/');
			try { $dir = $userFolder->get($dirRel); }
			catch (\OCP\Files\NotFoundException) { $dir = $userFolder->newFolder($dirRel); }
			$dir->newFile(basename($relPath), $body);
			http_response_code(201);
		}
	} catch (\Throwable $e) {
		error_log('files_picocms write proxy: ' . $e->getMessage());
		http_response_code(500);
	}
	exit;
}

// ── Raw file read (GET ?picocms_raw) ─────────────────────────────────────────
// Returns raw Markdown content for the inline editor.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['picocms_raw']) && $sitePath !== '') {
	if (!$writeGranted
		|| strpos($sitePath, '..') !== false
		|| strpos($sitePath, "\0") !== false
		|| pathinfo($sitePath, PATHINFO_EXTENSION) !== 'md'
	) {
		http_response_code(403);
		exit;
	}
	try {
		$filesRoot  = $dataDir . '/' . $uid . '/files';
		$relPath    = ltrim(substr($contentDir . '/' . $sitePath, strlen($filesRoot)), '/');
		$file       = \OC::$server->get(\OCP\Files\IRootFolder::class)->getUserFolder($uid)->get($relPath);
		header('Content-Type: text/plain; charset=utf-8');
		echo $file->getContent();
	} catch (\Throwable) {
		http_response_code(404);
	}
	exit;
}

// ── Delete proxy (DELETE) ────────────────────────────────────────────────────
// Deletes a page or uploaded media file (same whitelist as the write proxy);
// path traversal rejected; write access required.
if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && $sitePath !== '') {
	if (!$writeGranted
		|| strpos($sitePath, '..') !== false
		|| strpos($sitePath, "\0") !== false
		|| !in_array(strtolower(pathinfo($sitePath, PATHINFO_EXTENSION)), $putExtensions, true)
	) {
		http_response_code(403);
		exit;
	}
	try {
		$filesRoot  = $dataDir . '/' . $uid . '/files';
		$relPath    = ltrim(substr($contentDir . '/' . $sitePath, strlen($filesRoot)), '/');
		$userFolder = \OC::$server->get(\OCP\Files\IRootFolder::class)->getUserFolder($uid);
		$userFolder->get($relPath)->delete();
		http_response_code(204);
	} catch (\OCP\Files\NotFoundException) {
		http_response_code(404);
	} catch (\Throwable $e) {
		error_log('files_picocms delete proxy: ' . $e->getMessage());
		http_response_code(500);
	}
	exit;
}

// ── Reject unhandled write methods ───────────────────────────────────────────
// A PUT/DELETE that was not handled above (e.g. empty site path because the
// page carried no file path) must never fall through to Pico — that would
// return a rendered page with HTTP 200 and silently discard the write.
if (in_array($_SERVER['REQUEST_METHOD'], ['PUT', 'DELETE', 'POST'], true)) {
	http_response_code(405);
	header('Allow: GET, HEAD');
	exit;
}

// ── List images (GET ?picocms_list_images) ───────────────────────────────────
// Returns JSON array of image paths relative to the content dir, for the image picker.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['picocms_list_images'])) {
	if (!$writeGranted) {
		http_response_code(403);
		exit;
	}
	$images = [];
	$exts   = ['png', 'jpg', 'jpeg', 'gif', 'svg', 'webp'];
	try {
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($contentDir, FilesystemIterator::SKIP_DOTS)
		);
		foreach ($it as $file) {
			if (!$file->isFile()) {
				continue;
			}
			$ext = strtolower(pathinfo($file->getFilename(), PATHINFO_EXTENSION));
			if (!in_array($ext, $exts, true)) {
				continue;
			}
			$images[] = ltrim(substr($file->getPathname(), strlen($contentDir)), '/');
		}
	} catch (\Throwable) {}
	sort($images);
	header('Content-Type: application/json');
	echo json_encode($images);
	exit;
}

// Cluster SSO hop (master-hosted sites): the visitor has no session HERE, but
// files_sharding's cluster marker cookie (SsoCookie, set by the user's home node
// at login on the shared parent domain) says they are logged in on another
// node. Send the browser to that node's sso/issue endpoint; it obtains a
// one-time master token and bounces back to our /login exchange, which creates
// a master session for the user's directory account and returns to this URL.
// Then share detection sees the visitor's shares (edit buttons, private sites).
// A stale marker just comes straight back (anonymous). A short-lived host-only
// cookie stops the hop from repeating within a minute — no loops, and no query
// parameter (Pico derives its request URL from the query string).
// Master only: the master holds an account for every cluster user, so the
// exchange never has to create one; silo-hosted sites keep the old limits.
if ($currentUid === '' && empty($_COOKIE['files_sharding_sso_tried'])
	&& class_exists(\OCA\FilesSharding\Service\SsoCookie::class)) {
	try {
		$ssoCookie       = \OCP\Server::get(\OCA\FilesSharding\Service\SsoCookie::class);
		$shardingService = \OCP\Server::get(\OCA\FilesSharding\Service\ShardingService::class);
		$thisBase        = rtrim($scheme . '://' . $_SERVER['HTTP_HOST'] . $webRoot, '/');
		$home            = $ssoCookie->homeElsewhere();
		if ($home !== null && $shardingService->isMaster() && $thisBase === $shardingService->masterUrl()) {
			setcookie('files_sharding_sso_tried', '1', [
				'expires' => time() + 60, 'path' => '/', 'secure' => $scheme === 'https',
				'httponly' => true, 'samesite' => 'Lax',
			]);
			header('Location: ' . $home . '/index.php/apps/files_sharding/sso/issue'
				. '?target=' . urlencode($thisBase)
				. '&return=' . urlencode($_SERVER['REQUEST_URI']));
			http_response_code(302);
			exit;
		}
	} catch (\Throwable $e) {
		error_log('files_picocms sso hop: ' . $e->getMessage());
	}
}

$pico->loginToEditUrl = ''; // no longer needed; kept for theme compatibility
if (!$sdTrustedSite) {
	// Built-in themes, loaded from the app's own address (scripts are allowed only from there).
	$picoConfig['themes_url'] = $sdNcRoot . \OCP\Server::get(\OCP\App\IAppManager::class)->getAppWebPath('files_picocms') . '/themes';
}
$pico->setConfig($picoConfig);

// Image and media classes (.tiny/.small/.medium/.large-image, .modal-image) are
// the same on every site: one stylesheet and script from the app, added after
// the theme's own head so the sizes are uniform across themes.
$sdAppWeb = $sdNcRoot . \OCP\Server::get(\OCP\App\IAppManager::class)->getAppWebPath('files_picocms');
$sdAssetV = substr(md5((string)\OCP\Server::get(\OCP\App\IAppManager::class)->getAppVersion('files_picocms')), 0, 8);
$sdImagesHead = '<link rel="stylesheet" href="' . htmlspecialchars($sdAppWeb, ENT_QUOTES) . '/css/site-images.css?v=' . $sdAssetV . '">';
$sdImagesTail = '<script src="' . htmlspecialchars($sdAppWeb, ENT_QUOTES) . '/js/site-images.js?v=' . $sdAssetV . '" defer></script>';

if (!$sdTrustedSite) {
	// Untrusted site: scripts only from the app's own folder (served by the web server
	// itself, not overridable from a site) and from the app's MathJax copy, plus the
	// built-in templates' inline scripts, which carry this response's random nonce. A
	// script in the page content cannot know the nonce. No 'strict-dynamic' (a trusted
	// script cannot pass its rights on), no 'unsafe-eval', no caching of the page (the
	// nonce must not be reused).
	$sdNonce = base64_encode(random_bytes(18));
	$pico->sdCspNonce = $sdNonce;
	$pico->sdAllowedThemes = array_values(array_filter(scandir($appDir . '/themes'), static fn ($t) => $t[0] !== '.' && is_dir($appDir . '/themes/' . $t)));
	$sdAppUrl = $sdAppWeb . '/';
	$sdPageCsp = preg_replace("/script-src [^;]*;/", "script-src " . $sdAppUrl . " " . rtrim($baseUrl, '/') . "/mathjax/ 'nonce-" . $sdNonce . "';", $sdCsp);
	header('Content-Security-Policy: ' . $sdPageCsp);
	header('Cache-Control: no-store');
}

try {
	$sdHtml = $pico->run();
	if (is_string($sdHtml) && stripos($sdHtml, '</head>') !== false) {
		$sdHtml = preg_replace('~</head>~i', $sdImagesHead . '</head>', $sdHtml, 1);
		$sdHtml = stripos($sdHtml, '</body>') !== false
			? preg_replace('~</body>~i', $sdImagesTail . '</body>', $sdHtml, 1)
			: $sdHtml . $sdImagesTail;
	}
	echo $sdHtml;
} catch (\Throwable $e) {
	http_response_code(500);
	header('Content-Type: text/html; charset=utf-8');
	$msg = htmlspecialchars($e->getMessage(), ENT_QUOTES);
	$file = htmlspecialchars(str_replace(\OC::$SERVERROOT, '', $e->getFile()), ENT_QUOTES);
	echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>500 — Site Error</title>'
	   . '<style>body{font-family:sans-serif;padding:2em}pre{background:#f4f4f4;padding:1em;overflow:auto;border-radius:4px}</style></head>'
	   . '<body><h1>500 — Site Error</h1>'
	   . '<p><strong>' . $msg . '</strong></p>'
	   . '<p><code>' . $file . ':' . (int)$e->getLine() . '</code></p>'
	   . '</body></html>';
	error_log('files_picocms serve error [' . $siteName . ']: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
	exit;
}

// ── Helpers ───────────────────────────────────────────────────────────────────

/**
 * Live service pulse + participating institutions for the landing page.
 *
 * Cheap COUNT queries, cached (default 10 min) so anonymous landing-page hits
 * never touch the DB per request. Sources are the platform's real user model, not
 * oc_users (which on the master holds only service accounts): institutions are the
 * hidden schacHomeOrganization domain groups (user_group_admin), researchers are
 * the distinct members of those groups (every SAML login is added to its domain
 * group), groups are the user-created (non-hidden) groups, and public datasets are
 * public-link shares. Each block is guarded, so a node without user_group_admin
 * degrades to 0 rather than erroring. On multi-silo deployments the landing page is
 * served from the master, so shares are master-side; a service-wide share rollup is
 * the same aggregation the public-share catalog (Increment 2) will add.
 *
 * @return array{researchers:int,institutions:int,institution_list:string[],groups:int,public_datasets:int}
 */
function _pico_sd_stats(): array {
	$cache = null;
	try {
		$cf = \OC::$server->get(\OCP\ICacheFactory::class);
		if ($cf->isAvailable()) {
			$cache = $cf->createDistributed('files_picocms_stats');
		}
	} catch (\Throwable) {
		$cache = null;
	}
	if ($cache !== null) {
		$hit = $cache->get('landing');
		if (is_array($hit)) {
			return $hit;
		}
	}

	$out = [
		'researchers'      => 0,
		'institutions'     => 0,
		'institution_list' => [],
		'institution_top'  => [],
		'groups'           => 0,
		'public_datasets'  => 0,
	];
	$db = null;
	try {
		$db = \OC::$server->get(\OCP\IDBConnection::class);
	} catch (\Throwable) {
		$db = null;
	}
	$intParam = \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT;

	if ($db !== null) {
		// Researchers = distinct members of the (domain + user) groups. Every SAML
		// login is added to its schacHomeOrganization domain group, so this tracks
		// the real research user base regardless of which silo they live on.
		try {
			$q = $db->getQueryBuilder();
			$q->selectDistinct('uid')->from('uga_group_members');
			$res = $q->executeQuery();
			$n = 0;
			while (($res->fetch()) !== false) {
				$n++;
			}
			$res->closeCursor();
			$out['researchers'] = $n;
		} catch (\Throwable) {
		}

		// Institutions = hidden domain groups (one per schacHomeOrganization).
		try {
			$q = $db->getQueryBuilder();
			$q->select('gid')->from('uga_groups')
				->where($q->expr()->eq('hidden', $q->createNamedParameter(1, $intParam)));
			$res = $q->executeQuery();
			$insts = [];
			while (($row = $res->fetch()) !== false) {
				$g = (string)($row['gid'] ?? '');
				if ($g !== '') {
					$insts[] = $g;
				}
			}
			$res->closeCursor();
			sort($insts);
			$out['institution_list'] = $insts;
			$out['institutions']     = count($insts);
			// Largest institutions by member count (top 5) — shown by name; the
			// long tail is summarised as a number, never listed.
			try {
				$cq = $db->getQueryBuilder();
				$cq->select('m.gid')
					->selectAlias($cq->func()->count('m.uid'), 'n')
					->from('uga_group_members', 'm')
					->innerJoin('m', 'uga_groups', 'g', $cq->expr()->eq('g.gid', 'm.gid'))
					->where($cq->expr()->eq('g.hidden', $cq->createNamedParameter(1, $intParam)))
					->groupBy('m.gid')
					->orderBy('n', 'DESC')
					->setMaxResults(5);
				$cr = $cq->executeQuery();
				$top = [];
				while (($row = $cr->fetch()) !== false) {
					$top[] = (string)$row['gid'];
				}
				$cr->closeCursor();
				$out['institution_top'] = $top;
			} catch (\Throwable) {
				$out['institution_top'] = array_slice($insts, 0, 5);
			}
		} catch (\Throwable) {
		}

		// Groups = user-created (non-hidden) groups.
		try {
			$q = $db->getQueryBuilder();
			$q->select($q->func()->count('*', 'c'))->from('uga_groups')
				->where($q->expr()->eq('hidden', $q->createNamedParameter(0, $intParam)));
			$out['groups'] = (int)$q->executeQuery()->fetchOne();
		} catch (\Throwable) {
		}

		// Public datasets = public-link shares (share_type 3 = TYPE_LINK).
		try {
			$q = $db->getQueryBuilder();
			$q->select($q->func()->count('*', 'c'))->from('share')
				->where($q->expr()->eq('share_type', $q->createNamedParameter(3, $intParam)));
			$out['public_datasets'] = (int)$q->executeQuery()->fetchOne();
		} catch (\Throwable) {
		}
	}

	if ($cache !== null) {
		$cache->set('landing', $out, 300);
	}
	return $out;
}

/**
 * Public dataset catalog: public-link shares whose owner opted in via the share
 * attribute files_picocms:catalog_listed. Cached (5 min). LOCAL to this node for
 * now — on a multi-silo deployment the master will additionally merge each silo's
 * listings over the files_sharding internal API (later step); public link shares
 * live on the owner's node.
 *
 * Each entry: title (folder name), url (/s/<token> public link), institution
 * (owner's domain, if any), stime (unix). Newest first, capped.
 *
 * @return list<array{title:string,url:string,institution:string,stime:int}>
 */
/**
 * A catalogue entry prepared for its landing page: the fields a record page
 * shows (creators, year, licence, DOI, citation, download link, sizes) and a
 * schema.org Dataset in JSON-LD, so search engines (e.g. Google Dataset Search)
 * can index it. Values come from the entry's metadata where present (keys
 * matched case-insensitively), else from the share itself.
 */
function _pico_sd_dataset(array $e, string $landingUrl, string $publisher): array {
	$meta = is_array($e['meta'] ?? null) ? $e['meta'] : [];
	$get = static function (array $keys) use ($meta): string {
		foreach ($meta as $k => $v) {
			if (in_array(strtolower((string)$k), $keys, true) && trim((string)$v) !== '') {
				return trim((string)$v);
			}
		}
		return '';
	};
	$creators = $get(['authors', 'creators', 'creator', 'author']);
	if ($creators !== '' && ($j = json_decode($creators, true)) && is_array($j)) {
		$creators = implode('; ', array_map(static fn ($c) => is_array($c) ? (string)($c['name'] ?? '') : (string)$c, $j));
	}
	$creators = $creators !== '' ? $creators : (string)($e['owner_name'] ?? '');
	$date = $get(['publication_date', 'date', 'year']);
	$year = preg_match('/\b(19|20)\d\d\b/', $date, $m) ? $m[0] : (($e['stime'] ?? 0) ? date('Y', (int)$e['stime']) : '');
	$doi = preg_replace('#^(https?://(dx\.)?doi\.org/|doi:)#i', '', $get(['doi']));
	$license = $get(['license', 'licence']);
	$title = (string)($e['display_title'] ?? $e['title'] ?? '');
	$description = (string)($e['summary'] ?? '') ?: $get(['description']);
	$url = (string)($e['url'] ?? '');
	$isFolder = !empty($e['contents']) || (int)($e['files'] ?? 0) > 1;
	// Nextcloud's own download form on the share's host (in a cluster the master,
	// which forwards to the data's node) — not the legacy /shared/ form, whose
	// download handling depends on the web server's rewrites.
	$token = (string)($e['token'] ?? '');
	$p = parse_url($url);
	// '' = anyone with the link; 'password' / 'login' = the files need the link
	// password or an account (CatalogService 'access')
	$restricted = (string)($e['access'] ?? '') !== '';
	$download = ($token !== '' && !empty($p['host']))
		? ($p['scheme'] ?? 'https') . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . '/index.php/s/' . rawurlencode($token) . '/download'
		: '';
	$id = $doi !== '' ? 'https://doi.org/' . $doi : $landingUrl;
	// What the record is, for the bracketed description APA/Harvard put after the
	// title ("[Data set]"): the DOI record's DataCite resource type when it has one,
	// else the catalogue's kind (and a single file's media type); none for text.
	$byResourceType = [
		'Dataset' => 'Data set', 'Software' => 'Computer software', 'ComputationalNotebook' => 'Computational notebook',
		'Image' => 'Image', 'Audiovisual' => 'Audiovisual material', 'Collection' => 'Collection', 'Text' => '', 'Other' => '',
	];
	$rt = $get(['resource_type']);
	$mime = (string)($e['mime'] ?? '');
	$typeLabel = array_key_exists($rt, $byResourceType) ? $byResourceType[$rt] : match ((string)($e['kind'] ?? '')) {
		'dataset'  => 'Data set',
		'notebook' => 'Jupyter notebook',
		default    => str_starts_with($mime, 'image/') ? 'Image'
			: (str_starts_with($mime, 'video/') ? 'Video' : (str_starts_with($mime, 'audio/') ? 'Audio recording' : '')),
	};
	$citation = trim($creators . ($year !== '' ? ' (' . $year . ')' : '') . '. ' . $title . ($typeLabel !== '' ? ' [' . $typeLabel . ']' : '') . '. ' . $publisher . '. ' . $id);
	$ld = array_filter([
		'@context' => 'https://schema.org/',
		'@type' => 'Dataset',
		'name' => $title,
		// [text](url) links in the summary (rendered by the mdlinks filter) as plain text here
		'description' => $description !== '' ? preg_replace(PicoTwigExtension::MD_LINK, '$1', $description) : $title,
		'url' => $landingUrl,
		'identifier' => $doi !== '' ? 'https://doi.org/' . $doi : null,
		'creator' => _pico_sd_schema_creators($creators),
		'datePublished' => ($e['stime'] ?? 0) ? date('Y-m-d', (int)$e['stime']) : null,
		'license' => $license !== '' ? $license : null,
		// the record's own keywords (e.g. a DOI record's) rather than schema/tag names
		'keywords' => ($kw = array_values(array_filter(array_map('trim', explode(',', $get(['keywords', 'subject'])))))) !== [] ? $kw : (!empty($e['tags']) ? array_values($e['tags']) : null),
		// files behind a link password or a login (e.g. an embargo): no download offered
		'isAccessibleForFree' => !$restricted,
		'publisher' => ['@type' => 'Organization', 'name' => $publisher],
		'distribution' => $download !== '' && !$restricted ? [[
			'@type' => 'DataDownload',
			'contentUrl' => $download,
			'encodingFormat' => $isFolder ? 'application/zip' : null,
		]] : null,
	], static fn ($v) => $v !== null && $v !== '' && $v !== []);
	return $e + [
		'creators' => $creators,
		'year' => $year,
		'doi' => $doi,
		'license' => $license,
		'description' => $description,
		// the files themselves need the link password or a login: no direct download
		// (Browse files leads to Nextcloud's password or login prompt)
		'download_url' => $restricted ? '' : $download,
		// the file browser (Nextcloud's share page); /shared/<token> is the landing page itself
		'browse_url' => $download !== '' ? substr($download, 0, -strlen('/download')) : $url,
		// "Run this notebook" (single-file notebook records, when the pod service is
		// installed): the user_pods run page copies the notebook into the visitor's
		// files and opens it in a server; it asks for a login first when needed.
		// name = the shared file's own name (the record's display title may be a metadata title)
		'run_url' => $restricted ? '' : _pico_run_notebook_url($e, $mime, (string)($e['title'] ?? $title)),
		// "View this notebook": files_viewers' notebook page (rendered in the browser,
		// nothing started); shown before - and more prominently than - Run
		'view_url' => $restricted ? '' : _pico_view_notebook_url($download, $mime, $token),
		'landing_url' => $landingUrl,
		'citation' => $citation,
		// structured, for the citation box's styles (formatted in the browser)
		'cite_json' => json_encode([
			'creators' => array_values(array_filter(array_map('trim', preg_split('/\s*;\s*/', $creators)))),
			'year' => $year,
			'title' => $title,
			'publisher' => $publisher,
			'type' => $typeLabel,
			'doi' => $doi,
			'url' => $id,
		], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP),
		'size_human' => _pico_human_size((int)($e['size'] ?? -1)),
		'jsonld' => json_encode($ld, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP),
	];
}

function _pico_human_size(int $b): string {
	if ($b < 0) {
		return '';
	}
	foreach (['B', 'kB', 'MB', 'GB', 'TB'] as $i => $u) {
		if ($b < 1000 ** ($i + 1) || $u === 'TB') {
			return $i === 0 ? $b . ' B' : number_format($b / 1000 ** $i, $b / 1000 ** $i < 10 ? 1 : 0) . ' ' . $u;
		}
	}
	return '';
}

/**
 * A DOI's public record at DataCite (title, creators, year, publisher), for the
 * withdrawn page. Only findable DOIs are public; null for anything else. The
 * API is the one files_publish registers with (test or production).
 */
function _pico_sd_doi_record(string $doi): ?array {
	try {
		$api = rtrim(\OCP\Server::get(\OCP\IAppConfig::class)->getValueString('files_publish', 'datacite.apiUrl', ''), '/');
	} catch (\Throwable) {
		return null;
	}
	if ($api === '' || !preg_match('#^10\.\d+/[^\s]+$#', $doi)) {
		return null;
	}
	try {
		$resp = \OCP\Server::get(\OCP\Http\Client\IClientService::class)->newClient()->get($api . '/dois/' . $doi, [
			'timeout' => 10, 'headers' => ['Accept' => 'application/vnd.api+json'], 'http_errors' => false,
		]);
		if ($resp->getStatusCode() !== 200) {
			return null;
		}
		$a = json_decode((string)$resp->getBody(), true)['data']['attributes'] ?? null;
	} catch (\Throwable) {
		return null;
	}
	if (!is_array($a) || ($a['state'] ?? '') !== 'findable') {
		return null;
	}
	$pub = $a['publisher'] ?? '';
	return [
		'doi'       => $doi,
		'title'     => (string)($a['titles'][0]['title'] ?? $doi),
		'creators'  => implode('; ', array_map(static fn ($c) => (string)($c['name'] ?? ''), $a['creators'] ?? [])),
		'year'      => (string)($a['publicationYear'] ?? ''),
		'publisher' => is_array($pub) ? (string)($pub['name'] ?? '') : (string)$pub,
	];
}

/**
 * Whether a public-link token is a catalogue entry: the cached catalogue, then an
 * uncached look. If the catalogue cannot be read, the answer is yes, so a private
 * catalogue keeps the page private rather than show an entry.
 */
/** The user ID of the owner of the catalogue entry with this token, '' if it is not listed. */
function _pico_sd_token_owner(string $token): string {
	foreach (_pico_sd_catalog() as $e) {
		if (($e['token'] ?? '') === $token) {
			return (string)($e['owner'] ?? '');
		}
	}
	try {
		foreach (\OCP\Server::get(\OCA\FilesPicoCMS\Service\CatalogService::class)->clusterEntries() as $e) {
			if (($e['token'] ?? '') === $token) {
				return (string)($e['owner'] ?? '');
			}
		}
	} catch (\Throwable) {
	}
	return '';
}

function _pico_sd_token_listed(string $token): bool {
	foreach (_pico_sd_catalog() as $e) {
		if (($e['token'] ?? '') === $token) {
			return true;
		}
	}
	try {
		$fresh = \OCP\Server::get(\OCA\FilesPicoCMS\Service\CatalogService::class)->clusterEntries();
	} catch (\Throwable) {
		return true;
	}
	foreach ($fresh as $e) {
		if (($e['token'] ?? '') === $token) {
			return true;
		}
	}
	return false;
}

/**
 * Whether a creator name is an organisation rather than a person: written in
 * {braces}, or containing parentheses, digits or a word like University, Institute,
 * Collaboration, Team, Systems... Such names are never split into given and family
 * names (citations would otherwise read "team), D. W. A. E. S."). Same rule as the
 * citation box's script (themes/repository/index.twig).
 */
function _pico_sd_is_org(string $n): bool {
	return preg_match('/[(){}\d]|\b(universit\w*|institut\w*|collaboration|consortium|team|group|cent(er|re)|lab(oratory)?|department|systems|agency|council|society|foundation|project|initiative|network|survey|observatory|office|ministry|company|ltd|inc|gmbh|a\/s|aps|authors|contributors|developers|community|archive|examples)\b/i', $n) === 1;
}

/** "et al." and the like, alone or after "and": the list of creators goes on (not a person). */
function _pico_sd_is_etal(string $n): bool {
	return preg_match('/^(et\.?\s*al\.?|others|co-?authors|collaborators|colleagues|contributors)$/i', trim($n)) === 1;
}

/** schema.org creators: ';' separates creators; a person entry may join people with "and". */
function _pico_sd_schema_creators(string $creators): array {
	$out = [];
	foreach (array_filter(array_map('trim', preg_split('/\s*;\s*/', $creators))) as $n) {
		if (_pico_sd_is_etal($n)) {
			continue;
		}
		if (_pico_sd_is_org($n)) {
			$out[] = ['@type' => 'Organization', 'name' => trim($n, '{} ')];
			continue;
		}
		foreach (array_filter(array_map('trim', preg_split('/\s+(?:and|&)\s+/', $n))) as $person) {
			if (!_pico_sd_is_etal($person)) {
				$out[] = ['@type' => 'Person', 'name' => $person];
			}
		}
	}
	return $out;
}

/** The records that appear in lists (catalogue, front page): all but the unlisted ones. */
function _pico_sd_listed_only(array $catalog): array {
	return array_values(array_filter($catalog, static fn ($e) => empty($e['unlisted'])));
}

function _pico_sd_catalog(): array {
	$cache = null;
	try {
		$cf = \OC::$server->get(\OCP\ICacheFactory::class);
		if ($cf->isAvailable()) {
			$cache = $cf->createDistributed('files_picocms_stats');
		}
	} catch (\Throwable) {
		$cache = null;
	}
	if ($cache !== null) {
		$hit = $cache->get('catalog');
		if (is_array($hit)) {
			return $hit;
		}
	}
	// CLUSTER-WIDE: master aggregates the silos, a silo asks the master; falls
	// back to node-local entries on any failure. Logic lives in CatalogService
	// (shared with the internal/catalog endpoints).
	$out = [];
	try {
		$out = \OCP\Server::get(\OCA\FilesPicoCMS\Service\CatalogService::class)->clusterEntries();
	} catch (\Throwable $e) {
		error_log('files_picocms _pico_sd_catalog: ' . $e->getMessage());
	}
	if ($cache !== null) {
		$cache->set('catalog', $out, 300);
	}
	return $out;
}

/**
 * True if the share `attributes` JSON ([[scope,key,value],…]) contains a truthy
 * files_picocms:catalog_listed entry.
 */
function _pico_attr_listed(string $json): bool {
	if ($json === '') {
		return false;
	}
	$decoded = json_decode($json, true);
	if (!is_array($decoded)) {
		return false;
	}
	foreach ($decoded as $a) {
		if (is_array($a)
			&& (($a['scope'] ?? $a[0] ?? '') === 'files_picocms')
			&& (($a['key'] ?? $a[1] ?? '') === 'catalog_listed')) {
			$v = $a['value'] ?? $a[2] ?? false;
			return $v === true || $v === 1 || $v === '1' || $v === 'true';
		}
	}
	return false;
}

/**
 * Resolve a site name via the master's authoritative registry.
 * Only applicable on silos with files_sharding; returns null otherwise.
 */
function _pico_master_lookup(IConfig $config, string $siteName): ?array {
	$isMaster = $config->getSystemValue('files_sharding_master', false);
	if ($isMaster === true || $isMaster === 1 || $isMaster === '1' || $isMaster === 'true') {
		return null;
	}
	if (!class_exists(\OCA\FilesSharding\Service\InterServerClient::class)) {
		return null;
	}
	$url = rtrim((string)$config->getSystemValue('files_sharding_master_internal_url', ''), '/');
	if ($url === '') {
		$url = rtrim((string)$config->getSystemValue('files_sharding_master_url', ''), '/');
	}
	if ($url === '') {
		return null;
	}
	try {
		$client = \OCP\Server::get(\OCA\FilesSharding\Service\InterServerClient::class);
		$data   = $client->getDirect($url, 'internal/lookup', ['site' => $siteName], 'files_picocms');
		return (is_array($data) && !empty($data['site'])) ? $data : null;
	} catch (\Throwable) {
		return null;
	}
}

/**
 * Master-only self-heal: our authoritative registry missed a site. A silo→master
 * registry forward may have been lost during a transient master outage, leaving us
 * stale. Ask every silo we manage; the one that hosts the site answers. Returns the
 * site row with server_url pointing at the responding silo (for the redirect), or
 * null if no silo has it.
 *
 * A short negative cache stops scanner traffic (repeated misses for random names)
 * from fanning out to every silo on each request.
 */
function _pico_silo_broadcast_lookup(IConfig $config, string $siteName): ?array {
	if (!class_exists(\OCA\FilesSharding\Service\ShardingService::class)
		|| !class_exists(\OCA\FilesSharding\Service\InterServerClient::class)) {
		return null;
	}
	$cache = null;
	try {
		$cf    = \OCP\Server::get(\OCP\ICacheFactory::class);
		$cache = $cf->isAvailable() ? $cf->createLocal('files_picocms_heal') : null;
	} catch (\Throwable) {
	}
	if ($cache !== null && $cache->get($siteName)) {
		return null;
	}
	try {
		$sharding = \OCP\Server::get(\OCA\FilesSharding\Service\ShardingService::class);
		if (!$sharding->isMaster()) {
			return null;
		}
		$client = \OCP\Server::get(\OCA\FilesSharding\Service\InterServerClient::class);
		foreach ($sharding->getAllServers() as $server) {
			$apiBase = rtrim($sharding->apiUrlForServer($server), '/');
			if ($apiBase === '') {
				continue;
			}
			$data = $client->getDirect($apiBase, 'internal/lookup', ['site' => $siteName], 'files_picocms');
			if (is_array($data) && !empty($data['site'])) {
				// The silo that answered is the host — redirect there regardless of
				// the user→server assignment table's state on either node.
				$data['server_url'] = rtrim($server->getUrl(), '/');
				return $data;
			}
		}
	} catch (\Throwable $e) {
		error_log('files_picocms heal lookup: ' . $e->getMessage());
	}
	if ($cache !== null) {
		$cache->set($siteName, 1, 60);
	}
	return null;
}

/**
 * Is the site folder readable by the current user: the owner, or someone the
 * folder is shared with (local mount, or an outgoing user/group/federated
 * share of the owner's)? Same two strategies as the edit-access detection
 * further down; read-only, fail-closed.
 */
function _pico_site_shared_with_viewer(string $uid, string $contentDir, string $dataDir): bool {
	try {
		$viewer = \OC::$server->get(\OCP\IUserSession::class)->getUser();
		if ($viewer === null) {
			return false;
		}
		$viewerUid = $viewer->getUID();
		if ($viewerUid === $uid) {
			return true;
		}
		$filesRoot  = $dataDir . '/' . $uid . '/files';
		$relative   = ltrim(substr($contentDir, strlen($filesRoot)), '/');
		$rootFolder = \OC::$server->get(\OCP\Files\IRootFolder::class);
		$siteNode   = $rootFolder->getUserFolder($uid)->get($relative);
		if ($rootFolder->getUserFolder($viewerUid)->getById($siteNode->getId()) !== []) {
			return true;
		}
		$shareManager = \OC::$server->get(\OCP\Share\IManager::class);
		$cloudIdMgr   = \OC::$server->get(\OCP\Federation\ICloudIdManager::class);
		$groupManager = \OC::$server->get(\OCP\IGroupManager::class);
		foreach ([\OCP\Share\IShare::TYPE_REMOTE, \OCP\Share\IShare::TYPE_USER, \OCP\Share\IShare::TYPE_GROUP] as $type) {
			foreach ($shareManager->getSharesBy($uid, $type, $siteNode, false, -1) as $share) {
				if ($type === \OCP\Share\IShare::TYPE_GROUP) {
					$grp = $groupManager->get($share->getSharedWith());
					if ($grp !== null && $grp->inGroup($viewer)) {
						return true;
					}
					continue;
				}
				try {
					$sharedUser = $cloudIdMgr->resolveCloudId($share->getSharedWith())->getUser();
				} catch (\Throwable) {
					$sharedUser = strstr($share->getSharedWith(), '@', true) ?: $share->getSharedWith();
				}
				if ($sharedUser === $viewerUid) {
					return true;
				}
			}
		}
	} catch (\Throwable $e) {
		error_log('files_picocms private-site access: ' . $e->getMessage());
	}
	return false;
}

/**
 * "Run this notebook" address for a single-file notebook record: the user_pods
 * run page (copies the notebook into the visitor's files, opens it in a server;
 * login first when needed). '' when the pod service is not installed.
 */
function _pico_run_notebook_url(array $e, string $mime, string $title): string {
	if ($mime !== 'application/x-ipynb+json' || empty($e['token'])
		|| !class_exists(\OCA\UserPods\Service\PodService::class)) {
		return '';
	}
	// Built by hand: app routes are not loaded in this (remote.php) context. The
	// master's address is canonical; files_sharding sends a logged-in visitor on to
	// the node that is theirs.
	$base = '';
	if (class_exists(\OCA\FilesSharding\Service\ShardingService::class)) {
		try {
			$base = rtrim((string)\OCP\Server::get(\OCA\FilesSharding\Service\ShardingService::class)->masterUrl(), '/');
		} catch (\Throwable) {
		}
	}
	if ($base === '') {
		$base = rtrim((string)\OCP\Server::get(\OCP\IURLGenerator::class)->getAbsoluteURL('/'), '/');
	}
	return $base . '/index.php/apps/user_pods/run?' . http_build_query(['token' => (string)$e['token'], 'name' => $title]);
}

/**
 * "View this notebook" address for a single-file notebook record: files_viewers'
 * public notebook page on the share's host (the rendered notebook, nothing started).
 * '' without files_viewers, a download address or a notebook.
 */
function _pico_view_notebook_url(string $download, string $mime, string $token): string {
	if ($mime !== 'application/x-ipynb+json' || $download === '' || $token === ''
		|| !\OCP\Server::get(\OCP\App\IAppManager::class)->isEnabledForAnyone('files_viewers')) {
		return '';
	}
	// Built by hand (app routes are not loaded in this remote.php context), on the
	// download address's host: the share's own
	return substr($download, 0, strpos($download, '/index.php/') ?: 0)
		. '/index.php/apps/files_viewers/notebook?' . http_build_query(['token' => $token]);
}

/**
 * Find the effective _config.md for a given request path by walking upward
 * from the most-specific subdirectory to the site root. Returns frontmatter
 * from the first _config.md found (most-specific wins).
 */
function _pico_site_config(string $contentDir, string $sitePath): array {
	// Build candidate directories from most-specific to root
	$dirs = [$contentDir];
	if ($sitePath !== '') {
		$parts = explode('/', ltrim(dirname($sitePath), '.'));
		$cur   = $contentDir;
		foreach ($parts as $part) {
			if ($part === '' || $part === '.') {
				continue;
			}
			$cur    .= '/' . $part;
			$dirs[] = $cur;
		}
		$dirs = array_reverse($dirs); // most-specific first
	}

	foreach ($dirs as $dir) {
		$file = $dir . '/_config.md';
		if (file_exists($file)) {
			return _pico_parse_frontmatter($file);
		}
	}
	return [];
}

/**
 * Parse YAML frontmatter from a Markdown file.
 * Expects content to start with "---\n"; returns [] if not present or on error.
 */
function _pico_parse_frontmatter(string $filePath): array {
	$raw = file_get_contents($filePath);
	if ($raw === false || !str_starts_with($raw, "---\n")) {
		return [];
	}
	$end = strpos($raw, "\n---", 4);
	if ($end === false) {
		return [];
	}
	try {
		$parsed = Yaml::parse(substr($raw, 4, $end - 4));
		return is_array($parsed) ? $parsed : [];
	} catch (\Throwable) {
		return [];
	}
}

/**
 * Emit Cache-Control + Last-Modified + conditional 304 for a static file.
 * Exits with 304 if the client's If-Modified-Since matches.
 */
function _pico_cache_headers(string $filePath, int $maxAge): void {
	$mtime        = filemtime($filePath);
	$lastModified = gmdate('D, d M Y H:i:s', $mtime) . ' GMT';
	header('Cache-Control: public, max-age=' . $maxAge);
	header('Last-Modified: ' . $lastModified);
	$ifModifiedSince = $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '';
	if ($ifModifiedSince !== '' && strtotime($ifModifiedSince) >= $mtime) {
		http_response_code(304);
		exit;
	}
}

function _pico_mime(string $ext): string {
	return match ($ext) {
		'css'   => 'text/css',
		'js'    => 'application/javascript',
		'svg'   => 'image/svg+xml',
		'png'   => 'image/png',
		'jpg', 'jpeg' => 'image/jpeg',
		'gif'   => 'image/gif',
		'ico'   => 'image/x-icon',
		'html'  => 'text/html',
		'pdf'   => 'application/pdf',
		'woff'  => 'font/woff',
		'woff2' => 'font/woff2',
		'ttf'   => 'font/ttf',
		'eot'   => 'application/vnd.ms-fontobject',
		'nb'    => 'application/vnd.wolfram.mathematica',
		'webp'  => 'image/webp',
		'avif'  => 'image/avif',
		'bmp'   => 'image/bmp',
		'mp4', 'm4v' => 'video/mp4',
		'webm'  => 'video/webm',
		'ogv'   => 'video/ogg',
		'mov'   => 'video/quicktime',
		'mp3'   => 'audio/mpeg',
		'ogg', 'oga' => 'audio/ogg',
		'wav'   => 'audio/wav',
		'flac'  => 'audio/flac',
		'm4a'   => 'audio/mp4',
		'aac'   => 'audio/aac',
		'txt', 'csv', 'tsv', 'py', 'r', 'sh', 'tex', 'bib', 'log', 'dat' => 'text/plain; charset=utf-8',
		'json', 'ipynb' => 'application/json',
		'xml'   => 'application/xml',
		'zip'   => 'application/zip',
		default => 'application/octet-stream',
	};
}
