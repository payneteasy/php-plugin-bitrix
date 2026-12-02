<?php

namespace Paynet\Pay;

class PaynetEasyLogger
{
    /**
     * Log level constants for messages.
     */
    const LOG_LEVEL_DEBUG = 'DEBUG';
    const LOG_LEVEL_ERROR = 'ERROR';

    /**
     * First line of every log file: the files are PHP, so a web request to them
     * runs this line and gets nothing, whatever the web server is (nginx ignores .htaccess)
     */
    const LOG_GUARD = "<?php die(); ?>\n";

    // Days a log file is kept
    const LOG_DAYS = 30;

    // Context keys of customer and card data: their values are masked in the log
    const PERSONAL_KEYS = 'first[-_ ]?name|last[-_ ]?name|middle[-_ ]?name|name|surname|card[-_ ]?printed[-_ ]?name|holder|card[-_ ]?holder[-_ ]?name|cardholder|'
        . 'e-?mail|phone|mobile|tel|address1?|street|city|region|state|zip[-_ ]?code|zip|postcode|postal[-_ ]?code|country|'
        . 'ip[-_ ]?address|ip|login|bin|last[-_ ]?four[-_ ]?digits|'
        . 'credit[-_ ]?card[-_ ]?number|card[-_ ]?(?:no|num|number|pan)|pan|cvv2?|cvc2?|expire[-_ ]?(?:month|year)|card[-_ ]?exp[-_ ]?(?:month|year)';

    /**
     * @var string The path to the log file.
     */
    private string $logFilePath;
    
    /**
     * @var array Options for customizing log messages.
     */
    private array $options = [
        'prepareAsJson' => true,
        'showCurrentDate' => true,
        'showLogLevel' => true,
        'showBacktrace' => false,
        // Customer data and gateway answers are always masked, also for loggers
        // set up without this option
        'maskSensitiveData' => true,
        'additionalCommonText' => ''
    ];
    
    /**
     * @var array Custom log recording functions for different log levels.
     */
    private array $customRecordings = [];

    /**
     * @var PaynetEasyLogger|null Singleton instance.
     */
    private static ?self $instance = null;


    /**
     * Private constructor to prevent direct instantiation.
     */
    private function __construct() {}


    /**
     * Get the singleton instance of the logger.
     *
     * @return self The logger instance.
     */
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }
    
    
    /**
     * Set the log file path.
     *
     * @param string|null $filePath The path to the log file.
     *
     * @return self
     */
    public function setLogFilePath(?string $filePath = null): self
    {
        if (empty($filePath)) {
            $filePath = dirname(__DIR__, 3) . '/log/payneteasy.log';
        }
        $this->logFilePath = $filePath;
        $this->createLogDirectory();
        
        return $this;
    }


    /**
     * Set an option for customizing log messages.
     *
     * @param string $option The option to set ('prepareAsJson', 'showLogLevel', or 'showCurrentDate').
     * @param mixed $value The value to set for the option.
     *
     * @return self
     */
    public function setOption(string $option, $value): self
    {
        if (array_key_exists($option, $this->options)) {
            $this->options[$option] = $value;
        }
        
        return $this;
    }
    

    /**
     * Set a custom log recording function for a specific log level.
     *
     * @param callable $fnc The custom log recording function.
     * @param string $logLevel The log level for which the function is set.
     *
     * @return self
     */
    public function setCustomRecording(callable $fnc, string $logLevel): self
    {
        $this->customRecordings[$logLevel] = $fnc;
        
        return $this;
    }


    /**
     * Log a message with the specified log level.
     *
     * @param string $message The log message.
     * @param string $logLevel The log level ('DEBUG' or 'ERROR').
     *
     * @return void
     */
    private function log(string $message, string $logLevel): void
    {
        try {
            if (isset($this->customRecordings[$logLevel]) && is_callable($this->customRecordings[$logLevel])) {
                $customFunc = $this->customRecordings[$logLevel];
                $customFunc($message);
            } else {
                $this->writeToFile($message);
            }
        } catch (\Exception | PaynetEasyException $e) {
            // Handle a file write error
            error_log($e->getMessage());
        }
    }
    
    
    /**
     * Plain write to the file.
     *
     * @param string $message The log message.
     *
     * @return void
     */
    public function writeToFile(string $message)
    {
        // One file per day; files older than LOG_DAYS days are removed
        $directory = dirname(__DIR__, 2) . '/logs';
        $this->logFilePath = $directory . '/payneteasy-' . date('Y-m-d') . '.log.php';
        if (mt_rand(1, 50) === 1) {
            foreach ((array)glob($directory . '/payneteasy*.log.php') as $old) {
                if (is_file($old) && filemtime($old) < time() - self::LOG_DAYS * 86400) {
                    @unlink($old);
                }
            }
        }

        if (!self::appendProtected($this->logFilePath, $message . PHP_EOL)) {
            throw new PaynetEasyException('Не удалось выполнить запись в файл логирования.');
        }
    }
    
    
    /**
     * Prepare a log message with optional context and log level.
     *
     * @param string $message The log message.
     * @param array $context Optional context data to log with the message.
     * @param string $logLevel The log level ('DEBUG' or 'ERROR').
     *
     * @return string The prepared log message.
     */
    private function prepareMessage(string $message, array $context, string $logLevel): string
    {
        $resultMessage = '';

        if ($this->options['showCurrentDate']) {
            $resultMessage .= '[' . date('Y-m-d H:i:s') . '] ';
        }
        
        if ($this->options['showLogLevel']) {
            $resultMessage .= $logLevel . ' ';
        }
        
        if (!empty($this->options['additionalCommonText'])) {
            $resultMessage .= (string) $this->options['additionalCommonText'] . ' ';
        }
        
        if ($this->options['showBacktrace']) {
            $backtrace = $this->getBacktrace();
            if (!empty($backtrace)) $resultMessage .= $backtrace . ' ';
        }
        
        $resultMessage .= $message;
        
        if ($this->options['maskSensitiveData']) {
            $context = $this->maskSensitiveData($context);
        }

        if (!empty($context) && is_array($context)) {
            $resultMessage .= ' Context: ' . PHP_EOL;
            $resultMessage .= $this->options['prepareAsJson'] ? json_encode($context, JSON_UNESCAPED_UNICODE) : print_r($context, true);
        }

        return $resultMessage;
    }


    /**
     * Log a debug message with optional context.
     *
     * @param string $message The debug message.
     * @param array $context Optional context data to log with the message.
     *
     * @return void
     */
    public function debug(string $message, array $context = []): void
    {
        $message = $this->prepareMessage($message, $context, self::LOG_LEVEL_DEBUG);
        $this->log($message, self::LOG_LEVEL_DEBUG);
    }
    

    /**
     * Log an error message with optional context.
     *
     * @param string $message The error message.
     * @param array $context Optional context data to log with the message.
     *
     * @return void
     */
    public function error(string $message, array $context = []): void
    {
        $message = $this->prepareMessage($message, $context, self::LOG_LEVEL_ERROR);
        $this->log($message, self::LOG_LEVEL_ERROR);
    }


    /**
     * Appends a text to a log file that starts with LOG_GUARD.
     *
     * @param string $file Path of the .php log file.
     * @param string $text Text to append.
     *
     * @return bool
     */
    public static function appendProtected(string $file, string $text): bool
    {
        // The size check and the write are done under one lock:
        // a log cleared in between would otherwise lose its guard line
        $handle = @fopen($file, 'c');
        if ($handle === false) {
            return false;
        }

        $written = false;
        if (flock($handle, LOCK_EX)) {
            $stat = fstat($handle);
            if (!$stat || $stat['size'] === 0) {
                $text = self::LOG_GUARD . $text;
            }
            fseek($handle, 0, SEEK_END);
            $written = fwrite($handle, $text) === strlen($text);
            fflush($handle);
            flock($handle, LOCK_UN);
        }
        fclose($handle);

        return $written;
    }

    /**
     * Empties a log file, keeping its guard line. Uses the lock of appendProtected().
     *
     * @param string $file Path of the .php log file.
     *
     * @return bool
     */
    public static function clearProtected(string $file): bool
    {
        $handle = @fopen($file, 'c');
        if ($handle === false) {
            return false;
        }

        $cleared = false;
        if (flock($handle, LOCK_EX)) {
            $cleared = ftruncate($handle, 0)
                && rewind($handle)
                && fwrite($handle, self::LOG_GUARD) === strlen(self::LOG_GUARD);
            fflush($handle);
            flock($handle, LOCK_UN);
        }
        fclose($handle);

        return $cleared;
    }

    /**
     * Moves the open *.log files of the directory into protected *.log.php files.
     * Logs written by older versions of the module could be downloaded from the web.
     *
     * @param string $logDirectory
     *
     * @return void
     */
    public static function protectOldLogs(string $logDirectory): void
    {
        foreach ((array)glob(rtrim($logDirectory, '/') . '/*.log') as $old) {
            if (!is_file($old)) {
                continue;
            }
            $text = (string)file_get_contents($old);
            if ($text === '' || self::appendProtected($old . '.php', $text)) {
                @unlink($old);
            }
        }
    }

    /**
     * Create the log directory if it does not exist.
     *
     * @return void
     */
    private function createLogDirectory(): void
    {
        $logDirectory = dirname($this->logFilePath);
        if (!is_dir($logDirectory)) {
            mkdir($logDirectory, 0755, true);
        }
        // Block web access to the log files
        if (!file_exists($logDirectory . '/.htaccess')) {
            file_put_contents($logDirectory . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
        }
        self::protectOldLogs($logDirectory);
    }
    
    
    /**
     * Get function execution stack.
     *
     * @return string
     */
    private function getBacktrace(): string
    {
        $result = [];
        foreach (array_reverse(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 7)) as $key => $item) {
            if (!isset($item['function'])) continue;
            if (in_array($item['function'], ['sendRequest', 'debug', 'error'])) break;
            
            $className = '';
            if (
                isset($item['class']) && 
                !empty($item['class']) && 
                is_string($item['class'])
            ) {
                $classParts = explode('\\', $item['class']);
                $className = end($classParts);
            }
            
            $functionType = '';
            if (
                isset($item['type']) && 
                !empty($item['type']) &&
                is_string($item['type'])
            ) {
                $functionType = $item['type'];
            }
            
            $result[] = $className . $functionType . $item['function'];
        }
        
        if (count($result) > 3) $result = array_slice($result, -3);
        
        return implode(' > ', $result);
    }
    
    
    /**
     * Mask sensitive data in context array.
     *
     * @param array $context Context array.
     *
     * @return array
     */
    private function maskSensitiveData(array $context): array
    {
        // Customer data, card data and the bank page, in any part of the context
        $context = self::maskPersonalFields($context);

        // Mask the values in data
        $dataKeys = ['client_id', 'client_secret', 'login', 'pass'];
        foreach ($dataKeys as $key) {
            if (isset($context['data'][$key])) {
                $context['data'][$key] = self::maskValue($context['data'][$key]);
            }
        }

        // Replace tokens in response with their length
        $responseKeys = ['access_token', 'token'];
        foreach ($responseKeys as $key) {
            if (isset($context['response'][$key])) {
                $context['response'][$key] = 'cnt-' . (string) iconv_strlen($context['response'][$key]);
            }
        }

        // Mask the values in headers
        if (isset($context['headers'])) {
            foreach ($context['headers'] as $key => $header) {
                if (strpos($header, 'X-IBM-Client-Id: ') === 0) {
                    $context['headers'][$key] = 'X-IBM-Client-Id: ' . self::maskValue(substr($header, strlen('X-IBM-Client-Id: ')));
                } 
                if (strpos($header, 'Merchant-Authorization: ') === 0) {
                    $context['headers'][$key] = 'Merchant-Authorization: cnt-' . (string) iconv_strlen(substr($header, strlen('Merchant-Authorization: ')));
                } 
                elseif (strpos($header, 'Authorization: ') === 0) {
                    $context['headers'][$key] = 'Authorization: cnt-' . (string) iconv_strlen(substr($header, strlen('Authorization: ')));
                }
            }
        }

        return $context;
    }

    /**
     * Masks the customer and card fields of a context array at any depth; the bank
     * page (html) is replaced with its length.
     *
     * @param array $data
     *
     * @return array
     */
    private static function maskPersonalFields(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::maskPersonalFields($value);
            } elseif (is_string($key) && strtolower($key) === 'html') {
                $data[$key] = 'cnt-' . (string) strlen((string) $value);
            } elseif (is_string($key) && preg_match('/^(?:' . self::PERSONAL_KEYS . ')$/i', $key)) {
                $data[$key] = self::maskValue($value);
            }
        }

        return $data;
    }

    /**
     * Masks a value for the log: a hash of a short value can be reversed, so only
     * the first two characters and the length are kept.
     *
     * @param mixed $value
     *
     * @return string
     */
    private static function maskValue($value): string
    {
        $value = is_scalar($value) ? (string) $value : '';

        return mb_substr($value, 0, 2) . '***(' . mb_strlen($value) . ')';
    }

}
