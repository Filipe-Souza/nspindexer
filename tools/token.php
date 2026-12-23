<?php

/*
 * Manages access tokens from the command line. Tokens are not managed over
 * the web: the only kind of token reads the library, so there is none that
 * could be trusted to hand out more.
 *
 *   php tools/token.php mint <label>          create a token, shown once
 *   php tools/token.php list                  show the tokens (never the secrets)
 *   php tools/token.php revoke <id> [reason]  stop a token from working
 *   php tools/token.php remove <id>           delete a token's record
 *
 * The tokens file is TOKENS_FILE from the environment or from .env. To work
 * on another file, for example a copy that is deployed as a secret, add
 * --file <path>.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../lib/Auth.php';

function fail($message)
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

$args = array_slice($argv, 1);
$file = getenv('TOKENS_FILE') ?: '';
$iterations = Auth::ITERATIONS;
for ($i = 0; $i < count($args); $i++) {
    if ($args[$i] === '--file' || $args[$i] === '--iterations') {
        if (!isset($args[$i + 1])) {
            fail($args[$i] . " needs a value");
        }
        if ($args[$i] === '--file') {
            $file = $args[$i + 1];
        } else {
            $iterations = max(1, (int)$args[$i + 1]);
        }
        array_splice($args, $i, 2);
        $i--;
    }
}
if ($file === '' && is_readable(__DIR__ . '/../.env')) {
    foreach (file(__DIR__ . '/../.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (preg_match('/^\s*TOKENS_FILE\s*=\s*(.*)$/', $line, $match)) {
            $file = trim(trim($match[1]), "\"'");
        }
    }
}

$command = $args[0] ?? '';
if (!in_array($command, array('mint', 'list', 'revoke', 'remove'), true)) {
    fail("usage: php tools/token.php mint <label> | list | revoke <id> [reason] | remove <id>   [--file <tokens file>]");
}
if ($file === '') {
    fail("No tokens file: set TOKENS_FILE or pass --file <path>.");
}

try {
    $keys = Auth::readKeys($file);

    if ($command === 'mint') {
        $label = trim(implode(' ', array_slice($args, 1)));
        if ($label === '') {
            fail("Give the token a label that says who or what it is for, e.g.: mint \"Switch in the living room\"");
        }
        list($token, $record) = Auth::mint($label, $iterations);
        $keys[] = $record;
        Auth::writeKeys($file, $keys);
        echo "Token for \"" . $label . "\" (id " . $record['id'] . "). It is shown only this once:\n\n";
        echo "    " . $token . "\n\n";
        echo "Saved its record to " . $file . "\n";
        exit(0);
    }

    if ($command === 'list') {
        if (count($keys) === 0) {
            echo "No tokens in " . $file . "\n";
            exit(0);
        }
        foreach ($keys as $key) {
            $state = empty($key['revoked'])
                ? 'active'
                : 'revoked ' . ($key['revokedAt'] ?? '') . (empty($key['reason']) ? '' : ' (' . $key['reason'] . ')');
            echo ($key['id'] ?? '?') . "  " . ($key['created'] ?? '?') . "  " . $state . "  " . ($key['label'] ?? '') . "\n";
        }
        exit(0);
    }

    $id = $args[1] ?? '';
    $index = null;
    foreach ($keys as $i => $key) {
        if (($key['id'] ?? null) === $id) {
            $index = $i;
        }
    }
    if ($index === null) {
        fail("No token with id \"" . $id . "\" in " . $file);
    }

    if ($command === 'revoke') {
        $keys[$index]['revoked'] = true;
        $keys[$index]['revokedAt'] = gmdate('Y-m-d\TH:i:s\Z');
        $reason = trim(implode(' ', array_slice($args, 2)));
        if ($reason !== '') {
            $keys[$index]['reason'] = $reason;
        }
        Auth::writeKeys($file, $keys);
        echo "Revoked " . $id . " (" . ($keys[$index]['label'] ?? '') . "). It stops working on the next request.\n";
    } else {
        $label = $keys[$index]['label'] ?? '';
        unset($keys[$index]);
        Auth::writeKeys($file, $keys);
        echo "Removed " . $id . " (" . $label . ").\n";
    }
} catch (Exception $e) {
    fail($e->getMessage());
}
