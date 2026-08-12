<?php
/**
 * Prompturgy — bootstrap
 *
 * Loads constants, error handling, and every library file. Everything that is
 * not a public entry point lives under /lib and is denied by .htaccess.
 *
 * @author  g023 (github.com/g023)
 * @license MIT
 */

declare(strict_types=1);

define('PC_ROOT', dirname(__DIR__));
define('PC_LIB', PC_ROOT . '/lib');
define('PC_DATA', PC_ROOT . '/data');
define('PC_SEEDS', PC_ROOT . '/seeds');
define('PC_DB_FILE', PC_DATA . '/prompturgy.sqlite');
define('PC_KEYFILE', PC_ROOT . '/K.dat');
define('PC_APP_NAME', "g023's Prompturgy");
define('PC_APP_TAGLINE', 'The workshop for image prompts');
define('PC_VERSION', '1.0.0');

mb_internal_encoding('UTF-8');
date_default_timezone_set(@date_default_timezone_get() ?: 'UTC');

// Errors become exceptions so the API can always answer with JSON.
set_error_handler(static function (int $no, string $str, string $file = '', int $line = 0): bool {
    if (!(error_reporting() & $no)) {
        return false;
    }
    throw new ErrorException($str, 0, $no, $file, $line);
});

require_once PC_LIB . '/Util.php';
require_once PC_LIB . '/DB.php';
require_once PC_LIB . '/Schema.php';
require_once PC_LIB . '/Settings.php';
require_once PC_LIB . '/Targets.php';
require_once PC_LIB . '/Lexicon.php';
require_once PC_LIB . '/PromptEngine.php';
require_once PC_LIB . '/Doctor.php';
require_once PC_LIB . '/Repo.php';
require_once PC_LIB . '/Live.php';
require_once PC_LIB . '/LLM.php';
require_once PC_LIB . '/Providers/Ollama.php';
require_once PC_LIB . '/Providers/DeepSeek.php';
require_once PC_LIB . '/Conjurer.php';
require_once PC_LIB . '/Scout.php';
require_once PC_LIB . '/Http.php';
