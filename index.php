<?php

/*
 *
 * NSP Indexer, by pro'consule and jangrewe
 * https://github.com/proconsule/nspindexer
 *
 */

require 'lib/Setup.php';
$setup = new Setup(dirname( __FILE__ ) . '/.env');
require 'lib/NSP.php';
require 'lib/XCI.php';
require 'lib/Utils.php';


define('REGEX_TITLEID', $setup->get_env_key('REGEX_TITLEID'));
define('REGEX_TITLEID_BASE', $setup->get_env_key('REGEX_TITLEID_BASE'));
define('REGEX_TITLEID_UPDATE', $setup->get_env_key('REGEX_TITLEID_UPDATE'));
define('CACHE_DIR', $setup->get_env_key('CACHE_DIR'));

$gameDir = $setup->get_env_key('GAME_DIR');
$contentUrl = $setup->get_env_key('CONTENT_URL');
$allowedExtensions = explode(",", $setup->get_env_key('ALLOWED_EXTENSIONS'));
$enableNetInstall = $setup->get_env_key('ENABLE_NET_INSTALL');
$enableRename = $setup->get_env_key('ENABLE_RENAME');
$switchIp = $setup->get_env_key('CONSOLE_IP_ADDRESS');
$netInstallSrc = $setup->get_env_key('NET_INSTALL_SRC');
$keyFile = $setup->get_env_key('KEY_FILE');

// With STORAGE_NAME set, the library lives in an S3 (or S3-compatible) bucket
// instead of GAME_DIR. The list of files comes from the bucket, and each
// download goes through /index.php/files/<path>, which answers with a
// redirect to a time-limited link, so the file itself travels straight from
// the storage to the console.
define('STORAGE_LINK_LIFETIME', 12 * 60 * 60);
$storage = null;
if (!empty($setup->get_env_key('STORAGE_NAME'))) {
    require 'lib/S3.php';
    try {
        foreach (array('AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_REGION') as $key) {
            if (empty($setup->get_env_key($key))) {
                throw new RuntimeException("STORAGE_NAME is set but " . $key . " is missing");
            }
        }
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
    $contentUrl = $_SERVER['SCRIPT_NAME'] . '/files';
    // Files in a bucket cannot be renamed in place or opened for inspection.
    $enableRename = false;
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

if ($storage !== null && strpos($_SERVER['PATH_INFO'] ?? '', '/files/') === 0) {
    $file = substr($_SERVER['PATH_INFO'], strlen('/files/'));
    // Only what the indexer would list is handed out, never other objects
    // that happen to be in the bucket.
    // "." and ".." are refused as well: some storage servers resolve them,
    // which would reach outside STORAGE_PREFIX.
    if (!hasAllowedExtension($file) || array_intersect(explode('/', $file), array('', '.', '..'))) {
        http_response_code(404);
        die();
    }
    // A link is only good for the kind of request it was made for.
    $method = ($_SERVER['REQUEST_METHOD'] === 'HEAD') ? 'HEAD' : 'GET';
    header('Cache-Control: no-store');
    header('Location: ' . $storage->downloadUrl($file, STORAGE_LINK_LIFETIME, $method), true, 302);
    die();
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
        curl_close($ch);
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
        curl_close($ch);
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
    echo ($storage !== null) ? json_encode(array("int" => -1)) : renameRom(rawurldecode($_GET['rename']), isset($_GET['preview']));
    die();
} elseif (!empty($_GET['rominfo'])) {
    header("Content-Type: application/json");
    echo outputRomInfo(rawurldecode($_GET['rominfo']));
    die();
}

require 'page.html';

