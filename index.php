<?php

/*
 *
 * NSP Indexer, by pro'consule and jangrewe
 * https://github.com/proconsule/nspindexer
 *
 */

require 'lib/Setup.php';
$setup = new Setup(dirname( __FILE__ ) . '/.env');

// Without its required settings the application cannot run. A visitor is
// told only that, with nothing about the setup: which settings are missing
// goes to the server's log, for the administrator. ?health still answers,
// because the server is up, and so that it stays reachable to show this.
$missingSettings = $setup->missing();
if ($missingSettings) {
    if (isset($_GET['health'])) {
        header("Content-Type: application/json");
        header("Cache-Control: no-store");
        echo json_encode(array("ok" => true));
        die();
    }
    startupFailed("missing required settings: " . implode(", ", $missingSettings));
}

function startupFailed($reason)
{
    $message = "An error occurred trying to run the app. Contact the administrator.";
    error_log("nspindexer: cannot run, " . $reason);
    http_response_code(500);
    header("Cache-Control: no-store");
    // Anything but the plain page is a program asking (a console, the
    // page's own script), which gets the same words as JSON.
    $page = $_SERVER['REQUEST_METHOD'] === 'GET' && empty($_GET) && empty($_SERVER['PATH_INFO']);
    if (!$page) {
        header("Content-Type: application/json");
        echo json_encode(array("error" => $message));
        die();
    }
    header("Content-Type: text/html; charset=utf-8");
    echo <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <title>NSP Indexer</title>
    <link rel="icon" type="image/svg+xml" href="img/favicon.svg">
    <link href="css/bootstrap.min.css" rel="stylesheet">
    <link href="css/nspindexer.css" rel="stylesheet">
</head>
<body>
<div class="gate">
    <div class="gate-card startup-error" role="alert">
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" width="64" height="64" fill="#dc3545" aria-hidden="true">
            <path d="M16 8A8 8 0 1 1 0 8a8 8 0 0 1 16 0M5.354 4.646a.5.5 0 1 0-.708.708L7.293 8l-2.647 2.646a.5.5 0 0 0 .708.708L8 8.707l2.646 2.647a.5.5 0 0 0 .708-.708L8.707 8l2.647-2.646a.5.5 0 0 0-.708-.708L8 7.293z"/>
        </svg>
        <h1>NSP Indexer</h1>
        <p>An error occurred trying to run the app.</p>
        <p>Contact the administrator.</p>
    </div>
</div>
</body>
</html>
HTML;
    die();
}
require 'lib/NSP.php';
require 'lib/XCI.php';
require 'lib/Utils.php';


define('REGEX_TITLEID', $setup->get_env_key('REGEX_TITLEID'));
define('REGEX_TITLEID_BASE', $setup->get_env_key('REGEX_TITLEID_BASE'));
define('REGEX_TITLEID_UPDATE', $setup->get_env_key('REGEX_TITLEID_UPDATE'));
define('CACHE_DIR', $setup->get_env_key('CACHE_DIR'));

// A setting that switches something on. Settings arrive as text, so "false"
// has to be told apart from "true" here.
function envFlag($value)
{
    return !in_array(strtolower(trim((string)$value)), array('', '0', 'false', 'no', 'off'), true);
}

$gameDir = $setup->get_env_key('GAME_DIR');
// Every file is handed out by this script (index.php/files/<path>), which
// is where access is checked. CONTENT_URL is no longer used.
$contentUrl = $_SERVER['SCRIPT_NAME'] . '/files';
$allowedExtensions = explode(",", $setup->get_env_key('ALLOWED_EXTENSIONS'));
$enableNetInstall = envFlag($setup->get_env_key('ENABLE_NET_INSTALL'));
// Access tokens only read, and renaming changes the library, so there is
// nobody who may rename. ENABLE_RENAME is no longer used.
$enableRename = false;
$switchIp = $setup->get_env_key('CONSOLE_IP_ADDRESS');
$netInstallSrc = $setup->get_env_key('NET_INSTALL_SRC');
$keyFile = $setup->get_env_key('KEY_FILE');

// With STORAGE_NAME set, the library lives in an S3 (or S3-compatible) bucket
// instead of GAME_DIR. The list of files comes from the bucket, and each
// download answers with a redirect to a time-limited link, so the file
// itself travels straight from the storage to the console.
define('STORAGE_LINK_LIFETIME', 12 * 60 * 60);
// How long a download link made for a browser (?link) stays valid.
define('LINK_LIFETIME', 60 * 60);
$storage = null;
if (!empty($setup->get_env_key('STORAGE_NAME'))) {
    require 'lib/S3.php';
    try {
        $storage = new S3Storage(
            $setup->get_env_key('AWS_ACCESS_KEY_ID'),
            $setup->get_env_key('AWS_SECRET_ACCESS_KEY'),
            $setup->get_env_key('AWS_REGION'),
            $setup->get_env_key('STORAGE_NAME'),
            (string)$setup->get_env_key('STORAGE_ENDPOINT', ''),
            (string)$setup->get_env_key('STORAGE_PREFIX', '')
        );
    } catch (Exception $e) {
        storageFailed($e);
    }
}

function storageFailed($e)
{
    http_response_code(502);
    header("Content-Type: application/json");
    echo json_encode(array("error" => $e->getMessage()));
    die();
}

function storageListing()
{
    global $storage;
    try {
        return $storage->listFiles();
    } catch (Exception $e) {
        storageFailed($e);
    }
}

function hasAllowedExtension($file)
{
    global $allowedExtensions;
    $parts = explode('.', $file);
    return in_array(strtolower(array_pop($parts)), $allowedExtensions);
}

// Size of a library file, given by its path inside the library.
function libraryFileSize($file)
{
    global $gameDir, $storage;
    if ($storage !== null) {
        return storageListing()[$file] ?? 0;
    }
    return getFileSize($gameDir . '/' . $file);
}

if (!file_exists(CACHE_DIR)) {
    if (!@mkdir(CACHE_DIR)) {
        echo "Could not create the cache directory '" . CACHE_DIR . "', please make sure your webserver has write permission to the local directory.";
        die();
    }
}

if (!function_exists('curl_version')) {
    echo "curl extension isn't installed please install it and refresh page";
    die();
}

if (file_exists('config.php')) {
    require 'config.php';
}

// ---------------------------------------------------------------- access
//
// Nothing about the library is given out without an access token (see
// lib/Auth.php). Three things stay open, because closing them would lock
// everyone out: the empty page that asks for the token, ?auth, which trades a
// token for a session, and ?health, which only says the server is up.

require 'lib/Auth.php';

function respondJson($status, $data)
{
    http_response_code($status);
    header("Content-Type: application/json");
    header("Cache-Control: no-store");
    echo json_encode($data);
    die();
}

// True if the path is inside the application directory, which the web
// server hands out file by file without asking this script.
function insideApplication($path)
{
    $root = realpath(__DIR__);
    $real = realpath($path);
    if ($real === false) {
        // Not there yet: judge by where it would be created.
        $parent = realpath(dirname($path));
        $real = ($parent === false) ? $path : $parent . '/' . basename($path);
    }
    return $real === $root || strpos($real, $root . '/') === 0;
}

$tokensFile = (string)$setup->get_env_key('TOKENS_FILE', '');
foreach (array('CACHE_DIR' => CACHE_DIR, 'GAME_DIR' => ($storage === null) ? $gameDir : '', 'TOKENS_FILE' => $tokensFile) as $name => $path) {
    if ($path !== '' && $path !== null && insideApplication($path)) {
        error_log("nspindexer: " . $name . " is inside the web root, refusing to serve");
        respondJson(500, array("error" => $name . " points inside the web root, where the web server would give its contents to anyone. Move it outside and update the setting."));
    }
}
$auth = new Auth($tokensFile, CACHE_DIR);

function clientAddress()
{
    // A reverse proxy in front puts the client's address here.
    $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
    if ($forwarded !== '') {
        return trim(explode(',', $forwarded)[0]);
    }
    return $_SERVER['REMOTE_ADDR'] ?? '';
}

function bearerSession()
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($header === '' && function_exists('apache_request_headers')) {
        foreach (apache_request_headers() as $name => $value) {
            if (strtolower($name) === 'authorization') {
                $header = $value;
            }
        }
    }
    return (stripos($header, 'Bearer ') === 0) ? trim(substr($header, 7)) : null;
}

/*
 * POST ?auth with {"token": "nsp_..."} answers with a session to send as
 * "Authorization: Bearer <session>" from then on.
 */
function handleAuth()
{
    global $auth;
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respondJson(405, array("error" => "POST only."));
    }
    if (!$auth->configured()) {
        respondJson(503, array("error" => "No access token is configured on the server."));
    }
    $address = clientAddress();
    if (!$auth->allowAttempt($address)) {
        respondJson(429, array("error" => "Too many attempts. Wait a minute and try again."));
    }
    $body = (string)file_get_contents('php://input', false, null, 0, 4096);
    $request = json_decode($body, true);
    $token = is_array($request) ? ($request['token'] ?? '') : ($_POST['token'] ?? '');
    $key = is_string($token) ? $auth->verify($token) : null;
    if ($key === null) {
        // One answer for a malformed token, an unknown key, a wrong secret
        // and a revoked token: telling them apart would help a guesser.
        error_log("nspindexer: sign-in refused for " . $address);
        respondJson(401, array("error" => "Invalid token."));
    }
    list($session, $expires) = $auth->issueSession($key['id']);
    error_log("nspindexer: sign-in ok for key " . $key['id'] . " (" . ($key['label'] ?? '') . ") from " . $address);
    respondJson(200, array("ok" => true, "session" => $session, "expires" => $expires, "label" => $key['label'] ?? ''));
}

$route = null;
foreach (array('tinfoil', 'DBI', 'config', 'titles', 'metadata', 'thumb', 'banner', 'rename', 'rominfo', 'link', 'netinstall') as $name) {
    if (isset($_GET[$name])) {
        $route = $name;
        break;
    }
}
$requestedFile = null;
if (strpos($_SERVER['PATH_INFO'] ?? '', '/files/') === 0) {
    $route = 'files';
    $requestedFile = substr($_SERVER['PATH_INFO'], strlen('/files/'));
}

try {
    if (isset($_GET['health'])) {
        respondJson(200, array("ok" => true));
    }
    if (isset($_GET['auth'])) {
        handleAuth();
    }
    if ($route !== null) {
        if (!$auth->configured()) {
            respondJson(503, array("error" => "No access token is configured on the server."));
        }
        // A download link signed by this server is as good as a session,
        // for the one file it names and until it expires.
        $signed = $route === 'files' && isset($_GET['expires'], $_GET['signature'])
            && $auth->checkFileSignature($requestedFile, $_GET['expires'], $_GET['signature']);
        if (!$signed) {
            $session = bearerSession();
            if ($session === null || $auth->checkSession($session) === null) {
                header('WWW-Authenticate: Bearer realm="NSP Indexer"');
                respondJson(401, array(
                    "error" => ($session === null) ? "An access token is required." : "The session has ended. Sign in with the access token again.",
                    "auth" => "token"
                ));
            }
        }
    }
} catch (Exception $e) {
    error_log("nspindexer: " . $e->getMessage());
    respondJson(500, array("error" => $e->getMessage()));
}

// A path a client may ask for: something the indexer would list, written
// without "." or ".." (some storage servers resolve those, which would reach
// outside the library).
function isLibraryPath($file)
{
    return is_string($file) && hasAllowedExtension($file) && !array_intersect(explode('/', $file), array('', '.', '..'));
}

function encodePath($path)
{
    return implode('/', array_map('rawurlencode', explode('/', $path)));
}

// A link that needs no session: for a browser download, or a console that
// is told what to fetch.
function fileLink($file, $lifetime)
{
    global $storage, $auth, $contentUrl;
    if ($storage !== null) {
        return $storage->downloadUrl($file, $lifetime);
    }
    $expires = time() + $lifetime;
    return $contentUrl . '/' . encodePath($file) . '?expires=' . $expires . '&signature=' . $auth->signFile($file, $expires);
}

/*
 * Sends a file from GAME_DIR, whole or the part a Range header asks for.
 * Installers read a package in pieces and resume after a dropped
 * connection, so ranges are not optional here.
 */
function serveLibraryFile($file)
{
    global $gameDir;
    // The path has no "." or ".." in it (isLibraryPath), so it cannot leave
    // the library. Links placed in the library are followed, as they are
    // when the library is listed.
    $path = rtrim($gameDir, '/') . '/' . $file;
    if (!is_file($path)) {
        http_response_code(404);
        die();
    }
    $size = filesize($path);
    $first = 0;
    $last = $size - 1;
    $partial = false;
    $range = $_SERVER['HTTP_RANGE'] ?? '';
    if ($range !== '') {
        if (preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
            $first = $size; // not a single byte range: answer 416 below
        } elseif ($m[1] === '') {
            $first = max(0, $size - (int)$m[2]); // the last N bytes
            $first = ((int)$m[2] === 0) ? $size : $first;
        } else {
            $first = (int)$m[1];
            if ($m[2] !== '') {
                $last = min($last, (int)$m[2]);
            }
        }
        if ($first >= $size || $first > $last) {
            http_response_code(416);
            header("Content-Range: bytes */" . $size);
            die();
        }
        $partial = true;
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    set_time_limit(0);
    http_response_code($partial ? 206 : 200);
    header("Content-Type: application/octet-stream");
    header("Accept-Ranges: bytes");
    header("Cache-Control: private, no-store");
    header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode(basename($path)));
    header("Content-Length: " . ($last - $first + 1));
    if ($partial) {
        header("Content-Range: bytes " . $first . "-" . $last . "/" . $size);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'HEAD') {
        die();
    }
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        die();
    }
    fseek($handle, $first);
    $left = $last - $first + 1;
    while ($left > 0 && !connection_aborted()) {
        $chunk = fread($handle, (int)min($left, 1048576));
        if ($chunk === false || $chunk === '') {
            break;
        }
        echo $chunk;
        flush();
        $left -= strlen($chunk);
    }
    fclose($handle);
    die();
}

if ($route === 'files') {
    if (!isLibraryPath($requestedFile)) {
        http_response_code(404);
        die();
    }
    if ($storage !== null) {
        // A link is only good for the kind of request it was made for.
        $method = ($_SERVER['REQUEST_METHOD'] === 'HEAD') ? 'HEAD' : 'GET';
        header('Cache-Control: no-store');
        header('Location: ' . $storage->downloadUrl($requestedFile, STORAGE_LINK_LIFETIME, $method), true, 302);
        die();
    }
    serveLibraryFile($requestedFile);
}

if (isset($_GET["tinfoil"])) {
    header("Content-Type: application/json");
    header('Content-Disposition: filename="main.json"');
    echo outputTinfoil();
    die();
} elseif (isset($_GET["DBI"])) {
    header("Content-Type: text/plain");
    echo outputDbi();
    die();
}

$enableDecryption = false;
if (!empty($keyFile) && file_exists($keyFile)) {
    $keyList = parse_ini_file($keyFile);
    if (count($keyList) > 0 && !is_32bit()) {
        $enableDecryption = true;
    }
}

if (!extension_loaded('openssl') && $enableDecryption == true) {
    echo "openssl insn't installed please install it and refresh page";
    die();
}

$version = trim(file_get_contents('./VERSION'));

function outputRomInfo($path)
{
    global $gameDir, $storage;
    if ($storage === null && $romInfo = romInfo($gameDir . '/' . $path)) {
        return json_encode($romInfo);
    } else {
        return json_encode(array('int' => -1));
    }
}

function getFileList($path)
{
    global $storage;
    $arrFiles = array();
    if ($storage !== null) {
        foreach (array_keys(storageListing()) as $file) {
            if (hasAllowedExtension($file)) {
                array_push($arrFiles, $file);
            }
        }
    } else {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            if (!$file->isDir() && hasAllowedExtension($file)) {
                array_push($arrFiles, str_replace($path . '/', '', $file->getPathname()));
            }
        }
    }
    natcasesort($arrFiles);
    return array_values($arrFiles);
}

function getTitleIdType($titleId)
{
    if (preg_match('/' . REGEX_TITLEID_BASE . '/', $titleId) === 1) {
        return 'base';
    } elseif (preg_match('/' . REGEX_TITLEID_UPDATE . '/', $titleId) === 1) {
        return 'update';
    } elseif (preg_match('/' . REGEX_TITLEID . '/', $titleId) === 1) {
        return 'dlc';
    }
    return false;
}

function getBaseTitleId($titleId)
{
    if (getTitleIdType($titleId) == 'update') {
        return substr_replace($titleId, "000", -3);
    } elseif (getTitleIdType($titleId) == 'dlc') {
        return dlcIdToBaseId($titleId);
    }
    return strtoupper($titleId);
}

function dlcIdToBaseId($titleId)
{
    // find the Base TitleId (TitleId of the Base game with the fourth bit shifted by 1)
    $dlcBaseId = substr_replace($titleId, "000", -3);
    $offsetBit = hexdec(substr($dlcBaseId, 12, 1));
    $baseTitleBit = strtoupper(dechex($offsetBit - 1));
    return substr_replace($dlcBaseId, $baseTitleBit, -4, 1);
}

function matchTitleIds($files)
{
    $titles = [];
    // first round, get all Base TitleIds
    foreach ($files as $key => $file) {

        // check if we have a Base TitleId (0100XXXXXXXXY000, with Y being an even number)
        if (preg_match('/(?<=\[)' . REGEX_TITLEID_BASE . '(?=])/', $file, $titleIdMatches) === 1) {
            $titleId = $titleIdMatches[0];
            $titles[$titleId] = array(
                "path" => $file,
                "updates" => array(),
                "dlc" => array()
            );
            unset($files[$key]);
        }
    }

    $unmatched = [];
    // second round, match Updates and DLC to Base TitleIds
    foreach ($files as $key => $file) {
        if (preg_match('/(?<=\[)' . REGEX_TITLEID . '(?=])/', $file, $titleIdMatches) === 0) {
            // file does not have any kind of TitleId, skip further checks
            array_push($unmatched, $file);
            continue;
        }
        $titleId = $titleIdMatches[0];

        // find Updates (0100XXXXXXXXX800)
        if (preg_match('/^' . REGEX_TITLEID_UPDATE . '$/', $titleId) === 1) {

            if (preg_match('/(?<=\[v).+?(?=])/', $file, $versionMatches) === 1) {
                $version = $versionMatches[0];
                $baseTitleId = getBaseTitleId($titleId);
                // add Update only if the Base TitleId for it exists
                if (isset($titles[$baseTitleId])) {
                    $titles[$baseTitleId]['updates'][$version] = array(
                        "path" => $file
                    );
                }
            }

        } else {
            $baseTitleId = getBaseTitleId($titleId);
            // add DLC only if the Base TitleId for it exists
            if (isset($titles[$baseTitleId])) {
                $titles[$baseTitleId]['dlc'][$titleId] = array(
                    "path" => $file
                );
            }
        }

    }
    return array(
        'titles' => $titles,
        'unmatched' => $unmatched
    );
}

function getMetadata($type, $refresh = false)
{
    if (!$refresh && file_exists(CACHE_DIR . "/" . $type . ".json")) {
        $json = file_get_contents(CACHE_DIR . "/" . $type . ".json");
    } else {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, "https://tinfoil.media/repo/db/" . $type . ".json");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, 0);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) ');
        $json = curl_exec($ch);
        file_put_contents(CACHE_DIR . "/" . $type . ".json", $json);
    }
    return json_decode($json, true);
}

function refreshMetadata()
{
    $refreshed = array();
    foreach (array('versions', 'titles') as $type) {
        if (!file_exists(CACHE_DIR . "/" . $type . ".json") || filemtime(CACHE_DIR . "/" . $type . ".json") < (time() - 60 * 5)) {
            getMetadata($type, true);
            array_push($refreshed, $type);
        }
    }
    return json_encode(array(
        "int" => count($refreshed),
        "msg" => "Metadata " . ((count($refreshed) > 0) ? "updated: " . join(", ", $refreshed) : "not updated")
    ));
}

function outputConfig()
{
    global $contentUrl, $version, $enableNetInstall, $switchIp, $enableDecryption, $enableRename;
    return json_encode(array(
        "contentUrl" => $contentUrl,
        "version" => $version,
        "enableNetInstall" => $enableNetInstall,
        "enableRename" => $enableRename,
        "enableRomInfo" => $enableDecryption,
        "switchIp" => $switchIp
    ));
}

function outputTitles($forceUpdate = false)
{
    if (!$forceUpdate && file_exists(CACHE_DIR . "/games.json") && (filemtime(CACHE_DIR . "/games.json") > (time() - 60 * 5))) {
        $json = file_get_contents(CACHE_DIR . "/games.json");
    } else {
        global $gameDir;
        $versionsJson = getMetadata("versions");
        $titlesJson = getMetadata("titles");
        $titles = matchTitleIds(getFileList($gameDir));
        $output = array();
        foreach ($titles['titles'] as $titleId => $title) {
            // A title may be missing from the metadata (unlisted or brand
            // new): every lookup below has to cope with that.
            $meta = $titlesJson[$titleId] ?? array();
            $versions = $versionsJson[strtolower($titleId)] ?? array();
            $latestVersion = 0;
            $updateTitleId = substr_replace($titleId, "800", -3);
            if (isset($titlesJson[$updateTitleId]["version"])) {
                $latestVersion = $titlesJson[$updateTitleId]["version"];
            }
            $realeaseDate = DateTime::createFromFormat('Ynd', (string)($meta["releaseDate"] ?? ''));
            $latestVersionDate = $realeaseDate ? $realeaseDate->format('Y-m-d') : null;
            if (isset($versions[$latestVersion])) {
                $latestVersionDate = $versions[$latestVersion];
            }
            $game = array(
                "path" => $title["path"],
                "fileType" => guessFileType($gameDir . "/" . $title["path"]),
                "name" => $meta["name"] ?? null,
                "thumb" => $meta["iconUrl"] ?? null,
                "banner" => $meta["bannerUrl"] ?? null,
                "intro" => $meta["intro"] ?? null,
                "latest_version" => $latestVersion,
                "latest_date" => $latestVersionDate,
                "size" => $meta["size"] ?? null,
                "size_real" => libraryFileSize($title["path"])
            );
            $updates = array();
            foreach ($title["updates"] as $updateVersion => $update) {
                $updates[(int)$updateVersion] = array(
                    "path" => $update["path"],
                    "date" => $versions[$updateVersion] ?? null,
                    "size_real" => libraryFileSize($update["path"])
                );
            }
            $game['updates'] = $updates;
            $dlcs = array();
            foreach ($title["dlc"] as $dlcId => $d) {
                $dlcs[$dlcId] = array(
                    "path" => $d["path"],
                    "name" => $titlesJson[$dlcId]["name"] ?? null,
                    "size" => $titlesJson[$dlcId]["size"] ?? null,
                    "size_real" => libraryFileSize($d["path"])
                );
            }
            $game['dlc'] = $dlcs;
            $output[$titleId] = $game;
        }
        $json = json_encode(array(
            'titles' => $output,
            'unmatched' => $titles['unmatched']
        ));
        file_put_contents(CACHE_DIR . "/games.json", $json);
    }
    return $json;
}

/*
 * Serves a game's artwork from this server, so clients that cannot (or
 * should not) reach the image host themselves still get pictures. The image
 * is downloaded once and kept in the cache directory.
 *
 * Only a Title ID is accepted. The address comes from our own metadata,
 * never from the request.
 */
function outputArtwork($titleId, $kind)
{
    if (preg_match('/^' . REGEX_TITLEID_BASE . '$/i', $titleId) !== 1) {
        http_response_code(400);
        die();
    }
    $titleId = strtoupper($titleId);
    $file = CACHE_DIR . "/art_" . $kind . "_" . $titleId . ".jpg";
    if (!file_exists($file)) {
        // The list of games is small and already has the addresses; even a
        // stale copy will do here, so only build it if there is none.
        $gamesFile = CACHE_DIR . "/games.json";
        $games = json_decode(file_exists($gamesFile) ? file_get_contents($gamesFile) : outputTitles(), true);
        $url = $games['titles'][$titleId][$kind] ?? null;
        if (!is_string($url) || preg_match('#^https?://#i', $url) !== 1) {
            http_response_code(404);
            die();
        }
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
        curl_setopt($ch, CURLOPT_PROTOCOLS_STR, 'http,https');
        curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS_STR, 'http,https');
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) ');
        $data = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        // Keep only what really is a JPEG of a sane size.
        if ($data === false || $status != 200 || strlen($data) > 16 * 1024 * 1024 || substr($data, 0, 2) !== "\xFF\xD8") {
            http_response_code(502);
            die();
        }
        $tmp = $file . "." . getmypid() . ".tmp";
        file_put_contents($tmp, $data);
        rename($tmp, $file);
    }
    header("Content-Type: image/jpeg");
    header("Content-Length: " . filesize($file));
    header("Cache-Control: public, max-age=604800");
    readfile($file);
}

function outputTinfoil()
{
    global $gameDir, $contentUrl;
    $output = array();
    $fileList = getFileList($gameDir);
    asort($fileList);
    $output["total"] = count($fileList);
    $output["files"] = array();
    $urlSchema = getURLSchema();
    foreach ($fileList as $file) {
        if (!is_32bit()) {
            $output["files"][] = ['url' => $urlSchema . '://' . $_SERVER['SERVER_NAME'] . implode('/', array_map('rawurlencode', explode('/', $contentUrl . '/' . $file))), 'size' => libraryFileSize($file)];
        } else {
            $output["files"][] = ['url' => $urlSchema . '://' . $_SERVER['SERVER_NAME'] . implode('/', array_map('rawurlencode', explode('/', $contentUrl . '/' . $file))), 'size' => floatval(libraryFileSize($file))];
        }
    }
    $output['success'] = "NSP Indexer";
    return json_encode($output);
}

function outputDbi()
{
    global $contentUrl;
    global $gameDir;
    $urlSchema = getURLSchema();
    $fileList = getFileList($gameDir);
    $output = "";
    foreach ($fileList as $file) {
        $output .= $urlSchema . '://' . $_SERVER['SERVER_NAME'] . implode('/', array_map('rawurlencode', explode('/', $contentUrl . '/' . $file))) . "\n";
    }
    return $output;
}

/*
 * "Net install": tells a console that is waiting for it (TCP port 2000)
 * which files to fetch. The console cannot send a session, so it is given
 * signed links.
 */
function outputNetInstall()
{
    global $enableNetInstall, $netInstallSrc;
    $status = array("int" => -1);
    $files = $_POST["listFiles"] ?? null;
    $dstAddr = $_POST["dstAddr"] ?? '';
    if (!$enableNetInstall) {
        $status["msg"] = "Net install is switched off";
        respondJson(403, $status);
    }
    if (!is_array($files) || count($files) === 0 || !is_string($dstAddr) || $dstAddr === '') {
        $status["msg"] = "Nothing to install";
        respondJson(400, $status);
    }
    $source = envFlag($netInstallSrc) ? $netInstallSrc : $_SERVER['SERVER_ADDR'] . ':' . $_SERVER['SERVER_PORT'];
    $payload = "";
    foreach ($files as $file) {
        $file = rawurldecode((string)$file);
        if (!isLibraryPath($file)) {
            $status["msg"] = "Not a library file: " . $file;
            respondJson(400, $status);
        }
        $link = fileLink($file, STORAGE_LINK_LIFETIME);
        // Links into object storage are complete addresses already.
        $payload .= (preg_match('#^https?://#i', $link) === 1 ? $link : $source . $link) . "\n";
    }
    $payload = pack("N", strlen($payload)) . $payload;

    $socket = @socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
    if ($socket === false) {
        $status["msg"] = "Error Creating Socket";
    } elseif (@socket_connect($socket, $dstAddr, 2000) === false) {
        $status["msg"] = "Error Connecting to Socket";
    } elseif (@socket_write($socket, $payload, strlen($payload)) === false) {
        $status["msg"] = "Error Writing to Socket";
    } else {
        $status["msg"] = "OK";
        $status["int"] = 0;
    }
    respondJson(200, $status);
}

if (isset($_GET["config"])) {
    header("Content-Type: application/json");
    echo outputConfig();
    die();
} elseif (isset($_GET["titles"])) {
    header("Content-Type: application/json");
    echo outputTitles(isset($_GET["force"]));
    die();
} elseif (isset($_GET['metadata'])) {
    header("Content-Type: application/json");
    echo refreshMetadata();
    die();
} elseif (!empty($_GET['thumb'])) {
    outputArtwork($_GET['thumb'], 'thumb');
    die();
} elseif (!empty($_GET['banner'])) {
    outputArtwork($_GET['banner'], 'banner');
    die();
} elseif (!empty($_GET['rename'])) {
    header("Content-Type: application/json");
    http_response_code(403);
    echo json_encode(array("int" => -1, "msg" => "Access tokens only read the library, so files cannot be renamed here."));
    die();
} elseif (!empty($_GET['rominfo'])) {
    header("Content-Type: application/json");
    echo outputRomInfo(rawurldecode($_GET['rominfo']));
    die();
} elseif (isset($_GET['link'])) {
    // A download link for a browser, which cannot send the session along
    // when it follows a link.
    $file = rawurldecode((string)$_GET['link']);
    if (!isLibraryPath($file)) {
        respondJson(404, array("error" => "No such file."));
    }
    respondJson(200, array("url" => fileLink($file, LINK_LIFETIME), "expires" => time() + LINK_LIFETIME));
} elseif (isset($_GET['netinstall'])) {
    outputNetInstall();
} elseif ($route !== null) {
    // A known request with nothing in it, such as "?thumb=".
    respondJson(400, array("error" => "Incomplete request."));
}

require 'page.html';

