<?php

class Setup {

    private $required_env_keys;
    public function __construct($path)
    {
        $this->required_env_keys = [
            'GAME_DIR',
            'CONTENT_URL',
            'ALLOWED_EXTENSIONS',
            'ENABLE_NET_INSTALL',
            'ENABLE_RENAME',
            'CONSOLE_IP_ADDRESS',
            'NET_INSTALL_SRC',
            'KEY_FILE_PATH',
            'MAX_APP_MEMORY',
            'REGEX_TITLEID',
            'REGEX_TITLEID_BASE',
            'REGEX_TITLEID_UPDATE',
            'CACHE_DIR',
            'AWS_ACCESS_KEY_ID',
            'AWS_SECRET_ACCESS_KEY',
            'AWS_REGION',
            'STORAGE_NAME',
            'STORAGE_ENDPOINT',
            'STORAGE_PREFIX',
            'TOKENS_FILE',
        ];

        // The file is optional: the same settings can come from the
        // environment, which is how a container platform hands them over.
        // What is missing either way is reported by missing().
        if (is_readable($path)) {
            $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            foreach ($lines as $l){
                if (strpos(trim($l), '#') === 0) continue;
                list($name, $value) = explode('=', $l, 2);
                if (!in_array(trim($name), $this->required_env_keys, true)) {
                    echo "Required environment variable key not found: {$name}";
                }
                // Spaces and a Windows line ending go first, or they would
                // keep the closing quote from being removed.
                $value = trim(trim($value), "\"'");

                putenv(sprintf('%s=%s', trim($name), trim($value)));
            }
        }
    }

    /*
     * The settings the application cannot run without and that are not set,
     * by name. The library is either a bucket (STORAGE_NAME with its keys)
     * or a folder (GAME_DIR), so one of the two has to be there.
     */
    public function missing() {
        $required = [
            'ALLOWED_EXTENSIONS',
            'REGEX_TITLEID',
            'REGEX_TITLEID_BASE',
            'REGEX_TITLEID_UPDATE',
            'CACHE_DIR',
            'TOKENS_FILE',
        ];
        if ($this->is_set('STORAGE_NAME')) {
            array_push($required, 'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_REGION');
        } elseif ($this->is_set('AWS_ACCESS_KEY_ID') || $this->is_set('AWS_SECRET_ACCESS_KEY')) {
            // Keys without a bucket: the bucket's name was left out.
            $required[] = 'STORAGE_NAME';
        } elseif (!$this->is_set('GAME_DIR')) {
            $required[] = 'STORAGE_NAME (or GAME_DIR)';
        }

        $missing = [];
        foreach ($required as $key) {
            $name = explode(' ', $key)[0];
            if (!$this->is_set($name)) {
                $missing[] = $key;
            }
        }
        return $missing;
    }

    private function is_set($k) {
        $val = getenv($k);
        return $val !== false && trim($val) !== '';
    }

    public function get_env_key($k, $default = null) {
        $val = getenv($k);
        if ($val === false) {
            return $default;
        }
        return $val;
    }
}
