<?php namespace ZN\Console;
/**
 * ZN PHP Web Framework
 * 
 * "Simplicity is the ultimate sophistication." ~ Da Vinci
 * 
 * @package ZN
 * @license MIT [http://opensource.org/licenses/MIT]
 * @author  Ozan UYKUN [ozan@znframework.com]
 */

use Throwable;
use ZN\Base;
use ZN\Config;
use ZN\Request;
use ZN\Buffering;
use ZN\Filesystem;
use ZN\Lang;
use ZN\Support;
use DB;
use DBTool;
use ZN\Database\Properties;
use ZN\Protection\Json;
use ZN\Helpers\Converter;
use ZN\ErrorHandling\Errors;
use ZN\ErrorHandling\Exceptions;

/**
 * @codeCoverageIgnore
 */
class Async
{
    /**
     * Marker prepended to the bare proc key when a job is created while
     * the 'db' driver is active. It lets process() — running in a
     * separate CLI process that never called driver('db') itself —
     * detect from the proc id alone that it must switch to the 'db'
     * driver before reading the job's data, without needing that
     * driver choice to be duplicated in the CLI bootstrap.
     *
     * @var string DB_PROC_PREFIX
     */
    const DB_PROC_PREFIX = 'db__';

    /**
     * Keeps process ID.
     *
     * @var string $procId
     */
    protected static $procId = '';

    /**
     * Keeps process directory.
     * 
     * @var string $procDir
     */
    protected static $procDir = FILES_DIR;
    
    /**
     * Keeps soket URI.
     * 
     * @var string $socket
     */
    protected static $socketURI = '';
    
    /**
     * Keeps socket success
     * 
     * @var string $success
     */
    protected static $success = '';

    /**
     * Keeps socket error
     * 
     * @var string $error
     */
    protected static $error   = '';

    /**
     * Keeps the active storage driver ('file' or 'db').
     * 
     * @var string $driver
     */
    protected static $driver = 'file';

    /**
     * Keeps the table name used by the 'db' driver.
     * 
     * @var string $table
     */
    protected static $table = 'AsyncProcFiles';

    /**
     * Whether the 'db' driver's table has already been created/verified
     * in this process.
     *
     * @var bool $tablePrepared
     */
    protected static $tablePrepared = false;

    /**
     * Lock held by a command for as long as it runs, see lock().
     *
     * @var resource|null
     */
    protected static $lock = NULL;

    /**
     * Sets process directory.
     *
     * @param string $directory
     *
     * @return self
     */
    public static function setProcDirectory(string $directory) : Async
    {
        self::$procDir = $directory;

        return new self;
    }

    /**
     * Sets socket URI.
     * 
     * @param string $directory
     * 
     * @return self
     */
    public static function setSocketURI(string $socketURI) : Async
    {
        self::$socketURI = $socketURI;

        return new self;
    }

    /**
     * Sets the storage driver used to keep proc data.
     * 
     * Call this once (typically in the application's Initialize controller) with
     * Async::driver('db') to store procs in the application's currently connected
     * database instead of the filesystem. Not calling this, or calling it with
     * 'file', keeps the original file-based behavior unchanged.
     * 
     * @param string      $driver - 'file' or 'db'
     * @param string|null $table  = NULL - custom table name for the 'db' driver,
     *                               only needed if the default table name
     *                               ('AsyncProcFiles') collides with an existing,
     *                               differently structured table.
     * 
     * @return self
     */
    public static function driver(string $driver, ?string $table = NULL) : Async
    {
        self::$driver = $driver;

        if( $table !== NULL )
        {
            self::$table         = $table;
            self::$tablePrepared = false;
        }

        if( $driver === 'db' )
        {
            self::prepareTable();
        }

        return new self;
    }

    /**
     * Get process data.
     * 
     * @param string $procId = current-process
     * 
     * @return array
     */
    public static function getData(string $procId = '') : array
    {
        if( self::$driver === 'db' )
        {
            $key = self::dbKey($procId);

            $row = DB::where('procKey', $key)->get(self::$table)->row();

            return $row ? Json::decodeArray($row->data) : [];
        }

        $procFile = self::getProcFile($procId);

        if( is_file($procFile) )
        {
            return Json::decodeArray(file_get_contents($procFile));
        }

        return [];
    }

    /**
     * Get process Id.
     */
    public static function getProcId() : string
    {
        return self::$procId;
    }

    /**
     * Resolves the service PHP binary. The configured value may be a file path
     * or a bare command name (e.g. `php`) that is available in the PATH
     * environment variable.
     *
     * @param string $path Service PHP binary (Config/Services.php: processor.path)
     *
     * @return string|null Resolved binary path, NULL when it can not be found
     */
    protected static function resolveProcessorPath(string $path) : ?string
    {
        if( $path === '' )
        {
            return NULL;
        }

        if( is_file($path) )
        {
            return $path;
        }

        // A value with a directory part is a path, not a PATH command; it does not exist.
        if( strpbrk($path, '/\\') !== false )
        {
            return NULL;
        }

        $extensions = DIRECTORY_SEPARATOR === '\\'
                    ? array_merge([''], array_filter(explode(';', strtolower((string) getenv('PATHEXT')))) ?: ['.exe'])
                    : [''];

        foreach( explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory )
        {
            if( $directory === '' )
            {
                continue;
            }

            foreach( $extensions as $extension )
            {
                $file = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $path . $extension;

                if( is_file($file) )
                {
                    return $file;
                }
            }
        }

        return NULL;
    }

    /**
     * Validates the service PHP binary and its php.ini; stops the process when the path is
     * neither a valid file nor a command available in the PATH environment variable.
     *
     * php.ini handling depends on the operating system:
     *  - Windows: php.ini must exist next to the binary and is passed explicitly (-c) so the child
     *    process does not inherit the parent's configuration (e.g. FastCGI with different PHP versions).
     *  - Linux / macOS: the php.ini lives elsewhere (/etc/php/.../cli, Homebrew etc.), so it is used
     *    only when it exists next to the binary; otherwise PHP's own default lookup is used.
     *
     * @param string $path   Service PHP binary (Config/Services.php: processor.path)
     * @param string $procId
     *
     * @return array [resolved binary path, php.ini path or NULL]
     *
     * @throws \RuntimeException when the binary (or php.ini on Windows) cannot be found
     */
    protected static function validateProcessor(string $path, string $procId) : array
    {
        if( ! $binary = self::resolveProcessorPath($path) )
        {
            self::fail($procId, 'PHP_BINARY_NOT_FOUND', self::getLang('asyncBinaryNotFound', $path),
            [
                'servicePath' => $path,
                'configFile'  => (defined('CONFIG_DIR') ? CONFIG_DIR : 'Config/') . 'Services.php', // Active project's Config directory
                'configKey'   => 'processor.path'
            ]);
        }

        $phpIni = dirname($binary) . DIRECTORY_SEPARATOR . 'php.ini';

        if( file_exists($phpIni) )
        {
            return [$binary, $phpIni];
        }

        if( DIRECTORY_SEPARATOR === '\\' )
        {
            self::fail($procId, 'PHP_INI_NOT_FOUND', self::getLang('asyncIniNotFound', $phpIni),
            [
                'phpIniPath'       => $phpIni,
                'servicePath'      => $binary,
                'expectedLocation' => $phpIni
            ]);
        }

        return [$binary, NULL];
    }

    /**
     * Builds the command line of the background process.
     * Windows: quoted arguments, started directly (proc_open does not wait for it).
     * Linux / macOS: escaped arguments, output discarded and sent to the background so the
     * request does not wait for the process.
     *
     * @param string      $path    Resolved PHP binary
     * @param string|null $phpIni  php.ini path (NULL: PHP default lookup)
     * @param string      $command Zerocore command
     * @param string      $procId
     *
     * @return string
     */
    protected static function buildCommandLine(string $path, ?string $phpIni, string $command, string $procId) : string
    {
        $isWindows = DIRECTORY_SEPARATOR === '\\';
        $quote     = $isWindows ? function($value) { return '"' . $value . '"'; } : 'escapeshellarg';

        $commandLine = $quote($path);

        if( $phpIni !== NULL )
        {
            $commandLine .= ' -c ' . $quote($phpIni);
        }

        $commandLine .= ' zerocore ' . $command . ' ' . $quote($procId);

        return $isWindows ? $commandLine : $commandLine . ' > /dev/null 2>&1 &';
    }

    /**
     * Records a structured error report for the process and throws.
     *
     * @param string $procId
     * @param string $code
     * @param string $message
     * @param array  $details = []
     *
     * @throws \RuntimeException
     */
    protected static function fail(string $procId, string $code, string $message, array $details = []) : void
    {
        self::$procId = $procId;

        self::report
        ([
            'code'      => $code,
            'message'   => $message,
            'details'   => $details,
            'timestamp' => date('Y-m-d H:i:s')

        ], 'error');

        throw new \RuntimeException($message);
    }

    /**
     * Run command
     *
     * @param string $command
     * @param array  $data = []
     * @param string $name = NULL
     */
    public static function run(string $command, array $data = [], ?string $name = NULL) : string
    {
        $uniq = self::applyDriverPrefix($name ? preg_replace('/\W+/', '', $name) : uniqid());

        self::$procId = $procId = self::$procDir . $uniq;

        $processor = Config::default('ZN\Prompt\PromptDefaultConfiguration')::get('Services', 'processor');

        // The service PHP binary must exist before a process is started.
        [$path, $phpIni] = self::validateProcessor((string) $processor['path'], $procId);

        $commandLine = self::buildCommandLine($path, $phpIni, $command, $procId);

        // The record is written before the process is started: written
        // afterwards, a command that ends first would find nothing to
        // remove and its record would stay "pending" forever.
        $input = $data;

        $data['status'] =
        [
            'run'       => $command,
            'file'      => $uniq,
            'path'      => $procId,
            'startTime' => time()
        ];

        self::putData($uniq, $data);

        // Empty descriptor spec = no pipes (fully detached)
        $descriptorspec = [];
        $pipes = [];

        $open = proc_open($commandLine, $descriptorspec, $pipes);

        // A process that could not be started never removes its own record.
        if( ! is_resource($open) )
        {
            self::remove($procId);

            self::fail($procId, 'PROCESS_NOT_STARTED', self::getLang('asyncProcessNotStarted', $command), ['command' => $command]);
        }

        $startTime = $data['status']['startTime'];
        $data      = $input;

        // Get process status (Windows: fake status for popen)
        if( function_exists('proc_get_status') )
        {
            $data['status'] = proc_get_status($open);
        }
        else
        {
            // Windows popen: Create fake status
            $data['status'] = [
                'command' => $command,
                'pid' => 0,
                'running' => true,
                'signaled' => false,
                'stopped' => false,
                'exitcode' => -1,
                'termsig' => 0,
                'stopsig' => 0
            ];
        }

        $data['status']['run']      = $command;
        $data['status']['file']     = $uniq;
        $data['status']['path']     = self::$procId;
        $data['status']['startTime'] = $startTime;

        // Add PHP version information for debugging
        $data['php_info'] = [
            'parent_version' => PHP_VERSION,
            'parent_binary' => PHP_BINARY,
            'service_path' => $path,
            'service_version' => null, // Will be populated by child process
            'php_ini' => $phpIni ?? 'default',
            'sapi_name' => php_sapi_name()
        ];
        
        // Only completes the record if the command has not already finished.
        self::updateData($uniq, $data);

        return $procId;
    }

    /**
     * List
     * 
     * @return array
     */
    public static function list() : array
    {
        $processList = [];

        if( self::$driver === 'db' )
        {
            foreach( DB::get(self::$table)->result() as $row )
            {
                // 'procKey'/'addDate' are prepended (never overwritten, see
                // the '+' operator below) so callers that need to identify
                // or act on a specific entry (e.g. an admin listing view)
                // don't have to separately reach into the raw db row —
                // decodeArray()'s own keys always win if they ever collide.
                $processList[] = ['procKey' => $row->procKey, 'addDate' => $row->addDate] + Json::decodeArray($row->data);
            }

            return $processList;
        }

        foreach( Filesystem::getFiles(self::$procDir, NULL, true) as $file )
        {
            // Same 'procKey' addition as the 'db' branch above, for the
            // file driver: $file is already a full path (see clear()'s note
            // on Filesystem::getFiles()'s $isPath=true), so the key is its
            // basename, matching getProcKey()'s own derivation.
            $processList[] = ['procKey' => self::getProcKey($file)] + self::getData($file);
        }

        return $processList;
    }

    /**
     * Close proc
     * 
     * @param string $procId = current-process
     * 
     * @return string|false
     */
    public static function close(string $procId = '')
    {
        // The proc record must be cleaned up whether or not a pid could be
        // read back (a failed/empty read must not leave the record behind
        // forever — isFinish()/status() key the "still running" check off
        // its mere existence, see below). The pid is only needed to also
        // kill a still-running OS process, which is a separate concern; it
        // is read here, before remove() deletes the very record it comes
        // from.
        $pid = self::getData($procId)['status']['pid'] ?? NULL;

        // The main record is removed unconditionally, whether the job
        // succeeded or threw: when it threw, process() has already written
        // a separate '-error' report for it (see getError()), under its
        // own '-error'-suffixed key, which remove() never touches. That is
        // what's meant to stay behind for inspection — not this record,
        // which only holds the job's original input payload, not what
        // went wrong. status()/isFinish() check for that '-error' record's
        // existence directly (not this one's), so polling still correctly
        // stops either way.
        self::remove($procId);

        // Only after the record is gone, otherwise a finished command could
        // be taken for a lost one.
        if( $procId === '' )
        {
            self::unlock();
        }

        return $pid ? self::closeProcess($pid) : false;
    }

    /**
     * Close All Process
     *
     */
    public static function closeAll()
    {
        foreach( self::list() as $proc )
        {
            if( isset($proc['file']) )
            {
                self::close($proc['file']);
            }
        }
    }

    /**
     * Is Exists
     * 
     * @param string $procId = current-process
     * 
     * @return bool
     */
    public static function isExists(string $procId = '') : bool
    {
        if( self::$driver === 'db' )
        {
            return (bool) DB::where('procKey', self::getProcKey($procId))->get(self::$table)->row();
        }

        $procFile = self::getProcFile($procId);

        return is_file($procFile);
    }

    /**
     * Command process
     * 
     * @param string   $procId
     * @param callback $callable
     * @param bool     $displayError = false
     */
    public static function process(string $procId, callable $callable, bool $displayError = false) : void
    {
        self::$procId = $procId;

        // The CLI process never calls driver('db') itself — it reads the
        // choice back from the proc id, which run() marked at creation
        // time on the web side. This is the single source of truth: the
        // driver is only ever chosen where run() is called.
        if( strpos(self::getProcKey($procId), self::DB_PROC_PREFIX) === 0 )
        {
            self::driver('db');
        }

        self::lock($procId);

        $data = self::getData($procId);

        try
        {
            $callable($data, $procId);
        }
        catch( Throwable $e )
        {
            if( $displayError )
            {
                $error = 
                [
                    'code'    => $e->getCode(),
                    'message' => $e->getMessage(),
                    'file'    => $e->getFile(),
                    'line'    => $e->getLine(),
                    'trace'   => $e->getTrace()
                ];

                self::report($error, 'error');
            }
        }

        self::close();
    }
    
    /**
     * Remove process ID
     * 
     * @param string $procId = current-process
     * 
     * @return bool
     */
    public static function remove(string $procId = '') : bool
    {
        if( self::$driver === 'db' )
        {
            $key = self::dbKey($procId);

            if( ! DB::where('procKey', $key)->get(self::$table)->row() )
            {
                return false;
            }

            return (bool) DB::where('procKey', $key)->delete(self::$table);
        }

        $procFile = self::getProcFile($procId);

        if( is_file($procFile) )
        {
            return unlink($procFile);
        }

        return false;
    }
    
    /**
     * Deletes stale derived records (or files, for the 'file' driver) —
     * anything report()/output() wrote under a '-suffix' key (e.g.
     * '-error', '-output', '-report', or any other custom suffix a caller
     * passes to report()) that was never consumed by getError()/socket()/
     * displayError(). Nothing else in this class ever removes these on
     * its own, so without this they accumulate indefinitely once a caller
     * stops reading them back.
     *
     * A hyphen is what identifies one of these: run() only ever produces
     * a bare key from uniqid() or a \W-stripped $name, and
     * DB_PROC_PREFIX is 'db__' — none of those can ever contain a '-',
     * while every derived key is built as the base key plus '-' plus a
     * suffix (see report()). So "contains a hyphen" reliably matches
     * every derived record/file, including any custom suffix, while
     * never matching a job's own un-suffixed proc record (still pending,
     * or already closed by close()) — a currently running job can never
     * be swept up by mistake.
     *
     * This is deliberately a manual, on-demand cleanup: nothing in this
     * class calls it automatically on a timer. It only runs when the
     * application explicitly invokes it (e.g. from an admin action or
     * its own scheduled command).
     *
     * @param int $olderThanMinutes = 0 - 0 (default) removes all of them
     *                                 regardless of age; pass a positive
     *                                 number to only remove records/files
     *                                 at least that many minutes old.
     *
     * @return int number of removed records/files
     */
    public static function clear(int $olderThanMinutes = 0) : int
    {
        if( self::$driver === 'db' )
        {
            # CURRENT_TIMESTAMP is always UTC in SQLite.
            $date      = self::getDbDriver() === 'sqlite' ? 'gmdate' : 'date';
            $threshold = $olderThanMinutes > 0 ? $date('Y-m-d H:i:s', time() - $olderThanMinutes * 60) : NULL;

            DB::whereLike('procKey', '-');

            if( $threshold !== NULL )
            {
                DB::where('addDate <', $threshold);
            }

            $count = (int) DB::count('*')->get(self::$table)->value();

            if( $count > 0 )
            {
                DB::whereLike('procKey', '-');

                if( $threshold !== NULL )
                {
                    DB::where('addDate <', $threshold);
                }

                DB::delete(self::$table);
            }

            return $count;
        }

        $threshold = $olderThanMinutes > 0 ? time() - $olderThanMinutes * 60 : NULL;
        $removed   = 0;

        // Filesystem::getFiles($dir, $extension, $isPath = true) already
        // returns each entry prefixed with self::$procDir (same call shape
        // list() above uses), so $file here is already a full, usable path
        // — it must not be prefixed again.
        foreach( Filesystem::getFiles(self::$procDir, NULL, true) as $file )
        {
            if( strpos(basename($file), '-') === false )
            {
                continue;
            }

            if( $threshold !== NULL && is_file($file) && filemtime($file) > $threshold )
            {
                continue;
            }

            if( is_file($file) && unlink($file) )
            {
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * Create report
     * 
     * @param array $data
     * 
     * @return int
     */
    public static function report(array $data, string $suffix = 'report') : int
    {
        if( self::$driver === 'db' )
        {
            self::putData(self::getProcKey() . '-' . $suffix, $data);

            return 1;
        }

        return file_put_contents(self::$procId . '-' . $suffix, Json::encode($data));
    }

    /**
     * Output
     * 
     * @param array $data
     * 
     * @return int
     */
    public static function output(array $data) : int
    {
        return self::report($data, 'output');
    }

    /**
     * Reads back the error report() recorded for $procId (process() writes
     * one automatically when the job's callable throws and displayError
     * is true), if any. Consumes it — a second call for the same proc
     * returns NULL — matching socket()'s read-once '-output' handling.
     *
     * @param string $procId = current-process
     * @param bool   $remove = true - false leaves the report in place, for a
     *                                caller that can not be sure its answer
     *                                arrives (e.g. a page being left).
     *
     * @return array|null
     */
    public static function getError(string $procId = '', bool $remove = true) : ?array
    {
        return self::getReport($procId, 'error', $remove);
    }

    /**
     * Reads back what report() recorded for $procId under $suffix, whichever
     * driver is active.
     *
     * @param string $procId = current-process
     * @param string $suffix = 'report'
     * @param bool   $remove = true
     *
     * @return array|null
     */
    public static function getReport(string $procId = '', string $suffix = 'report', bool $remove = true) : ?array
    {
        $procId = $procId ?: self::$procId;

        if( self::$driver === 'db' )
        {
            $key = self::getProcKey($procId) . '-' . $suffix;

            $row = DB::where('procKey', $key)->get(self::$table)->row();

            if( ! $row )
            {
                return NULL;
            }

            if( $remove )
            {
                DB::where('procKey', $key)->delete(self::$table);
            }

            return Json::decodeArray($row->data);
        }

        $file = Base::suffix(self::getProcFile($procId), '-' . $suffix);

        if( ! is_file($file) )
        {
            return NULL;
        }

        $data = Json::decodeArray(file_get_contents($file));

        if( $remove )
        {
            unlink($file);
        }

        return $data;
    }

    /**
     * Creates socket
     */
    public static function socket()
    {
        $procId = $_POST['procId'] ?? '';

        // Proc ids are always server-generated (uniqid() or a \W-stripped
        // name, see run()); rejecting anything outside that character set
        // closes off path traversal (e.g. '../') in the file driver below
        // without affecting any legitimate value.
        if( ! preg_match('/^[A-Za-z0-9_]+$/', $procId) )
        {
            echo json_encode([]);

            exit;
        }

        if( self::$driver === 'db' )
        {
            $key = self::getProcKey($procId);

            if( DB::where('procKey', $key)->get(self::$table)->row() )
            {
                echo json_encode(['status' => 'processing']);
            }
            else
            {
                $outputKey = $key . '-output';
                $row       = DB::where('procKey', $outputKey)->get(self::$table)->row();

                if( $row )
                {
                    echo $row->data;

                    DB::where('procKey', $outputKey)->delete(self::$table);
                }
                else
                {
                    echo json_encode([]);
                }
            }

            exit;
        }

        $originFile = self::getProcFile($procId);

        $procFile = Base::suffix($originFile, '-output');

        if( is_file($originFile) )
        {
            echo json_encode(['status' => 'processing']);
        }
        else if( is_file($procFile) )
        {
            echo file_get_contents($procFile);

            unlink($procFile);
        }
        else
        {
            echo json_encode([]);
        }

        exit;
    }

    
    /**
     * Sets socket success 
     * 
     * @param callable $callback
     */
    public static function success(callable $callable)
    {
        self::$success = $callable;

        return new self;
    }

    /**
     * Sets socket error 
     * 
     * @param callable $callback
     */
    public static function error(callable $callable)
    {
        self::$error = $callable;

        return new self;
    }

    /**
     * @param string $procId
     * @param int    $time = 1000
     * 
     * @return string
     */
    public static function listen($procId, int $time = 1000) : string
    {
        $var = 'socket' . uniqid();

        $procData = ( is_scalar($procId) ? '"' . str_replace(self::$procDir, '', $procId) . '"' : Buffering\Callback::do($procId) );
        
        $return =
        '   
            var ' . $var . ' = setInterval(function()
            {
                $.ajax
                ({
                    url: "' . Request::getSiteURL(self::$socketURI) . '",
                    type: "post",
                    dataType: "json",
                    data: {procId: ' . $procData . '},
                    success: function(data)
                    {
                        ' . (self::$success ? Buffering\Callback::do(self::$success) : '') . '
                        
                        if( data.status != "processing" )
                        {
                            clearInterval(' . $var . ');
                        }
                    },
                    error: function(data)
                    {
                        ' . (self::$error ? Buffering\Callback::do(self::$error) : '') . '
                    }
                })
            }, ' . $time . ');
        ';

        self::$success = '';

        return $return;
    }

    /**
     * Status
     * 
     * @param string ...$procIds
     * 
     * @return array
     */
    public static function status(string ...$procIds) : array
    {
        $pending = [];

        foreach( $procIds as $procId )
        {
            // A record whose job errored is kept around by close() instead
            // of being removed (see close()), so its mere existence is no
            // longer enough to mean "still running" — an error-flagged
            // record counts as finished here too.
            if( self::isExists(self::getProcKey($procId) . '-error') )
            {
                continue;
            }

            // The command never started or died before removing its record.
            if( self::isLost($procId) )
            {
                self::closeLost($procId);

                continue;
            }

            if( self::$driver === 'db' )
            {
                if( DB::where('procKey', self::getProcKey($procId))->get(self::$table)->row() )
                {
                    $pending[$procId] = 1; # pending.
                }

                continue;
            }

            $procFile = self::getProcFile($procId);

            if( is_file($procFile) )
            {
                $pending[$procFile] = 1; # pending.
            }
        }

        return $pending;
    }

    /**
     * Is finish
     * 
     * @param string ...$procIds
     * 
     * @return bool
     */
    public static function isFinish(string ...$procIds) : bool
    {
        return  ! in_array(1, self::status(...$procIds));
    }

    /**
     * Dispay Report
     * 
     * @param string $errorFile
     * 
     * @return string
     */
    public static function displayError(string $errorFile) : string
    {
        // Legitimate values are always a server-generated proc key plus a
        // literal '-report'/'-error'/'-output' suffix (see report()), so
        // only letters, digits, underscore and hyphen are expected; this
        // closes off path traversal (e.g. '../') in the file driver below
        // without affecting any legitimate value.
        if( ! preg_match('/^[A-Za-z0-9_\-]+$/', $errorFile) )
        {
            return Errors::message(self::getLang('asyncFileNotFound'));
        }

        if( self::$driver === 'db' )
        {
            $row = DB::where('procKey', $errorFile)->get(self::$table)->row();

            if( $row )
            {
                $data = Json::decodeArray($row->data);

                return Buffering\Callback::do(function() use($data)
                { 
                    Exceptions::table($data['code'] ?? NULL, $data['message'], $data['file'], $data['line'], $data['trace']); 
                });
            }

            return Errors::message(self::getLang('asyncFileNotFound'));
        }

        if( is_file($file = self::$procDir . $errorFile) && ( $fileContent = file_get_contents($file) ) ) 
        {
            $data = Json::decodeArray($fileContent);

            return Buffering\Callback::do(function() use($data)
            { 
                Exceptions::table($data['code'] ?? NULL, $data['message'], $data['file'], $data['line'], $data['trace']); 
            });
        }
        
        return Errors::message(self::getLang('asyncFileNotFound'));
    }

    /**
     * Loop
     * 
     * @param int $count
     * @param int $waitSecond
     * @param callable $callback
     */
    public static function loop(int $count, int $waitSecond, callable $callback)
    {
        $i = 1;

        while( true )
        {
            $callback($i, $waitSecond);

            if( $i == $count )
            {
                self::close();
            }

            $i++;

            sleep($waitSecond);
        }
    } 

    /**
     * Loop Every Hour
     * 
     * @param callable $callback
     * @param bool     $firstTrigger = true
     */
    public static function loopEveryHour(callable $callback, bool $firstTrigger = true)
    {
        $check = false;

        while( true )
        {
            if( ! $check )
            {
                $minute = (int) date('i');
                $second = (int) date('s');
    
                $remaining = ((60 - $minute) * 60) - $second;
            }
            else
            {
                $remaining = 3600;
            }

            if( $firstTrigger === true )
            {
                $callback();
            }
            
            sleep($remaining);

            if( $firstTrigger === false )
            {
                $callback();
            }

            $check = true;
        }
    }

    /**
     * Loop Every Minute
     * 
     * @param callable $callback
     * @param bool     $firstTrigger = true
     */
    public static function loopEveryMinute(callable $callback, bool $firstTrigger = true)
    {
        $check = false;

        while( true )
        {
            if( ! $check )
            {
                $second = (int) date('s');
    
                $remaining = 60 - $second;
            }
            else
            {
                $remaining = 60;
            }

            if( $firstTrigger === true )
            {
                $callback();
            }
            
            sleep($remaining);

            if( $firstTrigger === false )
            {
                $callback();
            }

            $check = true;
        }
    }

    /**
     * Is Run
     * 
     * @param string $procId = current-process
     * 
     * @return bool
     */
    public static function isRun(string $procId = '') : bool
    {
        if( $pid = self::getData($procId)['status']['pid'] ?? NULL )
        {
            if( stripos(php_uname('s'), 'win') > -1 ) 
            {
                $output = [];
    
                exec("tasklist /FI \"PID eq $pid\"", $output);
                
                foreach( $output as $line) 
                {
                    if( strpos($line, (string)$pid) !== false ) 
                    {
                        return true;
                    }
                }
            } 
            else 
            {
                exec("ps -p $pid", $output);
                
                if( count($output) > 1 ) 
                {
                    return true;
                }
            }
        }
        
        return false;
    }

    /**
     * Whether the record of $procId is still there although its process is
     * gone. Only checked on Windows: elsewhere the recorded pid belongs to
     * the shell that sent the command to the background, not to the command.
     *
     * A running command is recognized by its lock, which costs nothing. The
     * process list can take seconds to query, so it is only asked for a
     * command without a lock, once it had three seconds to start.
     *
     * @param string $procId
     *
     * @return bool
     */
    protected static function isLost(string $procId) : bool
    {
        if( DIRECTORY_SEPARATOR !== '\\' || ! $status = self::getData($procId)['status'] ?? NULL )
        {
            return false;
        }

        $age = time() - ($status['startTime'] ?? 0);

        if( $age < 3 || self::isLocked($procId) )
        {
            return false;
        }

        // Without a pid the request that started the command was interrupted.
        if( empty($status['pid']) )
        {
            return $age >= 30;
        }

        // A command removes its record before it exits, so the record has to
        // be looked up again after the process is seen to be gone.
        return self::isDeadProcess((int) $status['pid']) && self::getData($procId);
    }

    /**
     * Whether Windows positively reports that $pid does not exist. A failed
     * query is not taken as a dead process.
     *
     * @param int $pid
     *
     * @return bool
     */
    protected static function isDeadProcess(int $pid) : bool
    {
        $output = [];

        exec('tasklist /NH /FO CSV /FI "PID eq ' . $pid . '"', $output, $exitCode);

        $output = trim(implode("\n", $output));

        return $exitCode === 0 && $output !== '' && strpos($output, '"' . $pid . '"') === false;
    }

    /**
     * Removes the record of a lost process and leaves an '-error' report for
     * getError().
     *
     * @param string $procId
     *
     * @return void
     */
    protected static function closeLost(string $procId) : void
    {
        $command = self::getData($procId)['status']['run'] ?? '';
        $current = self::$procId;

        self::$procId = self::getProcFile($procId);

        self::report
        ([
            'code'      => 'PROCESS_LOST',
            'message'   => self::getLang('asyncProcessLost', $command),
            'file'      => $command,
            'line'      => 0,
            'trace'     => [],
            'timestamp' => date('Y-m-d H:i:s')

        ], 'error');

        self::remove($procId);

        self::$procId = $current;

        if( is_file($lockFile = self::getLockFile($procId)) )
        {
            @unlink($lockFile);
        }
    }

    /**
     * Holds a lock until the command ends. The operating system releases it
     * however the process ends, so isLocked() can tell a running command
     * without querying the process list. Only needed where isLost() checks.
     *
     * @param string $procId
     *
     * @return void
     */
    protected static function lock(string $procId) : void
    {
        if( DIRECTORY_SEPARATOR !== '\\' || ! $lock = @fopen(self::getLockFile($procId), 'c') )
        {
            return;
        }

        if( flock($lock, LOCK_EX | LOCK_NB) )
        {
            self::$lock = $lock;
        }
    }

    /**
     * Releases the lock of the current command.
     *
     * @return void
     */
    protected static function unlock() : void
    {
        if( self::$lock )
        {
            fclose(self::$lock);

            self::$lock = NULL;

            @unlink(self::getLockFile(self::$procId));
        }
    }

    /**
     * Whether a running command holds the lock of $procId.
     *
     * @param string $procId
     *
     * @return bool
     */
    protected static function isLocked(string $procId) : bool
    {
        if( ! is_file($file = self::getLockFile($procId)) || ! $lock = @fopen($file, 'c') )
        {
            return false;
        }

        $isLocked = ! flock($lock, LOCK_EX | LOCK_NB);

        fclose($lock);

        return $isLocked;
    }

    /**
     * Kept in the temporary directory, whatever the driver is: files in the
     * proc directory are listed as jobs.
     *
     * @param string $procId
     *
     * @return string
     */
    protected static function getLockFile(string $procId) : string
    {
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zn-async-' . md5(REAL_BASE_DIR . self::getProcKey($procId)) . '.lock';
    }

    /**
     * Returns a message of the Console language file.
     *
     * @param string      $key
     * @param string|null $value = NULL - replaces '%'
     *
     * @return string
     */
    protected static function getLang(string $key, ?string $value = NULL) : string
    {
        return (string) Lang::default('ZN\Console\ConsoleDefaultLanguage')::select('Console', $key, $value);
    }

    /**
     * protected get proc file
     */
    protected static function getProcFile(string $procId = '')
    {
        $procFile = $procId ? Base::prefix($procId, self::$procDir) : self::$procId;

        // The file is removed by another process, PHP would keep reporting
        // it as existing from its stat cache.
        clearstatcache(true, $procFile);

        return $procFile;
    }

    /**
     * Returns the bare proc key (the proc directory prefix stripped off),
     * used as the row identifier ('procKey' column) by the 'db' driver.
     *
     * Deliberately procDir-independent: $procId may be read back in a
     * separate CLI process whose self::$procDir default never matches
     * the web process's configured value, so a literal
     * str_replace(self::$procDir, ...) is not reliable across that
     * boundary. The key run() ever produces (uniqid(), or $name with
     * \W stripped) never contains a path separator, so taking the
     * final path segment is equivalent whenever procDir does match,
     * and correct even when it doesn't.
     *
     * @param string $procId = current-process
     *
     * @return string
     */
    protected static function getProcKey(string $procId = '') : string
    {
        $procId = $procId ?: self::$procId;

        return basename(str_replace('\\', '/', $procId));
    }

    /**
     * Prepends DB_PROC_PREFIX when the 'db' driver is active, otherwise
     * returns $uniq unchanged. Used by run() to build a new job's key.
     *
     * @param string $uniq
     *
     * @return string
     */
    protected static function applyDriverPrefix(string $uniq) : string
    {
        return self::$driver === 'db' ? self::DB_PROC_PREFIX . $uniq : $uniq;
    }

    /**
     * Resolves $procId to the exact procKey a 'db'-driver job is stored
     * under, automatically — so getData()/remove() (and, built on top of
     * them, close()/isRun()) match a caller's bare, independently
     * recomputed name (e.g. a cron command row's name + branch) without
     * that caller having to pre-format it itself. Idempotent on a key
     * that already carries the 'db__' prefix (e.g. one derived from
     * run()'s own return value), so it never double-prefixes.
     *
     * Deliberately only used by getData() and remove(): isExists(),
     * getError(), socket() and status() key on a '-error'/'-output'
     * suffixed form of this same value, and preg_replace('/\W+/', ...)
     * would strip that suffix's hyphen — those keep using getProcKey()
     * directly, unchanged.
     *
     * @param string $procId
     *
     * @return string
     */
    protected static function dbKey(string $procId) : string
    {
        $key = preg_replace('/\W+/', '', self::getProcKey($procId));

        return strpos($key, self::DB_PROC_PREFIX) === 0 ? $key : self::DB_PROC_PREFIX . $key;
    }

    /**
     * Writes proc data through the active driver: a JSON file for 'file',
     * an insert/update against the proc table for 'db'.
     *
     * @param string $key
     * @param array  $data
     *
     * @return void
     */
    protected static function putData(string $key, array $data) : void
    {
        if( self::$driver === 'db' )
        {
            $json = self::jsonForSqlStorage($data);

            // duplicateCheckUpdate('procKey')->insert(...) is internally the
            // exact same check-then-update-or-insert sequence this method
            // used to spell out by hand (see DB::duplicateCheckProcess()) —
            // kept here for codebase-convention consistency, not because it
            // changes behavior or atomicity.
            DB::duplicateCheckUpdate('procKey')->insert(self::$table, ['procKey' => $key, 'data' => $json]);

            return;
        }

        file_put_contents(self::$procDir . $key, Json::encode($data));
    }

    /**
     * Rewrites an existing proc record; never creates one.
     *
     * @param string $key
     * @param array  $data
     *
     * @return void
     */
    protected static function updateData(string $key, array $data) : void
    {
        if( self::$driver === 'db' )
        {
            DB::where('procKey', $key)->update(self::$table, ['data' => self::jsonForSqlStorage($data)]);

            return;
        }

        if( is_file(self::getProcFile($key)) )
        {
            self::putData($key, $data);
        }
    }

    /**
     * Encodes $data for the 'db' driver's insert/update path.
     *
     * The query builder (Connection::nailEncode()) escapes backslashes itself
     * where the driver needs it, so the JSON must be passed as it is. Doubling
     * them here as well would corrupt the stored JSON.
     *
     * @param array $data
     *
     * @return string
     */
    protected static function jsonForSqlStorage(array $data) : string
    {
        return Json::encode($data);
    }

    /**
     * Returns the application's configured database driver name
     * (mysqli, postgres, sqlite, sqlserver, oracle, odbc).
     *
     * @return string
     */
    protected static function getDbDriver() : string
    {
        return Config::get('Database', 'database')['driver'] ?? 'mysqli';
    }

    /**
     * Returns the 'db' driver's expected table columns, adjusted for the
     * active database driver's identifier case folding (PostgreSQL lowercases
     * unquoted identifiers, Oracle uppercases them; the other supported
     * drivers preserve the declared case, so no adjustment is needed for
     * them).
     *
     * @return array
     */
    protected static function getExpectedColumns() : array
    {
        $columns = ['ID', 'procKey', 'data', 'addDate'];

        switch( self::getDbDriver() )
        {
            case 'postgres':

                return array_map('strtolower', $columns);

            case 'oracle':

                return array_map('strtoupper', $columns);

            default:

                return $columns;
        }
    }

    /**
     * Reads the given table's existing column names using the query syntax
     * of the active database driver.
     *
     * @param string $table
     *
     * @return array
     */
    protected static function getExistingColumns(string $table) : array
    {
        switch( self::getDbDriver() )
        {
            case 'postgres':

                $rows = DB::query("SELECT column_name FROM information_schema.columns WHERE table_name = '" . $table . "' ORDER BY ordinal_position")->resultArray();

                return array_column($rows, 'column_name');

            case 'sqlite':

                $rows = DB::query('PRAGMA table_info(' . $table . ')')->resultArray();

                return array_column($rows, 'name');

            case 'sqlserver':

                $rows = DB::query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = '" . $table . "' ORDER BY ORDINAL_POSITION")->resultArray();

                return array_column($rows, 'COLUMN_NAME');

            case 'oracle':

                // Identifiers are unquoted in createTableSql(), so Oracle
                // stores (and reports back) the table name in upper case.
                $rows = DB::query("SELECT COLUMN_NAME FROM USER_TAB_COLUMNS WHERE TABLE_NAME = '" . strtoupper($table) . "' ORDER BY COLUMN_ID")->resultArray();

                return array_column($rows, 'COLUMN_NAME');

            case 'odbc':

                // MS Access (ZN's odbc driver) has no SQL-queryable catalog
                // (no information_schema, no portable system table), so an
                // existing table's columns can not actually be read back
                // here. Expected columns are returned as-is, which skips the
                // structure-mismatch check for this driver only; tableExists()
                // is what guards table creation for odbc.
                return self::getExpectedColumns();

            default: // mysqli

                Support::driver(['mysqli', 'postgres', 'sqlite', 'sqlserver', 'oracle', 'odbc'], self::getDbDriver());

                $rows = DB::query('SHOW COLUMNS FROM `' . $table . '`')->resultArray();

                return array_column($rows, 'Field');
        }
    }

    /**
     * Returns the CREATE TABLE statement for the 'db' driver's proc table,
     * written in the syntax of the active database driver.
     *
     * @param string $table
     *
     * @return string
     */
    protected static function createTableSql(string $table) : string
    {
        switch( self::getDbDriver() )
        {
            case 'postgres':

                return 'CREATE TABLE ' . $table . ' (
                    ID SERIAL PRIMARY KEY,
                    procKey VARCHAR(191) NOT NULL UNIQUE,
                    data TEXT NULL,
                    addDate TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                )';

            case 'sqlite':

                return 'CREATE TABLE "' . $table . '" (
                    "ID" INTEGER PRIMARY KEY AUTOINCREMENT,
                    "procKey" VARCHAR(191) NOT NULL UNIQUE,
                    "data" TEXT,
                    "addDate" DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                )';

            case 'sqlserver':

                return 'CREATE TABLE [' . $table . '] (
                    [ID] INT IDENTITY(1,1) PRIMARY KEY,
                    [procKey] VARCHAR(191) NOT NULL UNIQUE,
                    [data] NVARCHAR(MAX) NULL,
                    [addDate] DATETIME NOT NULL DEFAULT GETDATE()
                )';

            case 'oracle':

                // Requires Oracle 12c or newer (GENERATED ... AS IDENTITY).
                // Identifiers are left unquoted on purpose, see getExistingColumns().
                return 'CREATE TABLE ' . $table . ' (
                    ID NUMBER GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                    procKey VARCHAR2(191) NOT NULL UNIQUE,
                    data CLOB NULL,
                    addDate TIMESTAMP DEFAULT CURRENT_TIMESTAMP NOT NULL
                )';

            case 'odbc':

                // Identifiers bracket-quoted as MS Access expects; AUTOINCREMENT
                // is its own standalone type here, not a modifier on INTEGER.
                return 'CREATE TABLE [' . $table . '] (
                    [ID] AUTOINCREMENT PRIMARY KEY,
                    [procKey] VARCHAR(191) NOT NULL UNIQUE,
                    [data] MEMO NULL,
                    [addDate] DATETIME NOT NULL DEFAULT Now()
                )';

            default: // mysqli

                Support::driver(['mysqli', 'postgres', 'sqlite', 'sqlserver', 'oracle', 'odbc'], self::getDbDriver());

                // The table's charset/collation must match the app's actual
                // connection charset (Config/Database.php), not a hardcoded
                // value: a mismatch (e.g. table in utf8mb4 while the
                // connection negotiates plain utf8) makes MySQL silently
                // corrupt/truncate any stored value containing a multi-byte
                // character the connection's charset can't represent.
                $connection = Config::get('Database', 'database');
                $charset    = $connection['charset']    ?? 'utf8';
                $collation  = $connection['collation']   ?? ($charset . '_general_ci');

                return 'CREATE TABLE `' . $table . '` (
                    `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `procKey` VARCHAR(191) NOT NULL,
                    `data` LONGTEXT NULL,
                    `addDate` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`ID`),
                    UNIQUE KEY `procKey` (`procKey`)
                ) ENGINE=InnoDB DEFAULT CHARSET=' . $charset . ' COLLATE=' . $collation;
        }
    }

    /**
     * Creates the 'db' driver's proc table in the application's currently
     * connected database if it does not exist yet, using the active database
     * driver's own SQL syntax. If a table with the same name already exists
     * with a different column structure, an exception is thrown instead of
     * silently reusing it, so a custom table name can be supplied via
     * Async::driver('db', 'CustomTableName'). Exception: for odbc (MS
     * Access), this structure check can not be performed (see
     * getExistingColumns()), so an existing table with the configured name
     * is always assumed to be compatible.
     *
     * @return void
     */
    protected static function prepareTable() : void
    {
        if( self::$tablePrepared )
        {
            return;
        }

        Support::driver(['mysqli', 'postgres', 'sqlite', 'sqlserver', 'oracle', 'odbc'], self::getDbDriver());

        $table = Properties::$prefix . self::$table;

        if( self::tableExists($table) )
        {
            if( self::getExistingColumns($table) !== self::getExpectedColumns() )
            {
                throw new \RuntimeException(self::getLang('asyncTableStructureMismatch', self::$table));
            }
        }
        else
        {
            try
            {
                DB::execQuery(self::createTableSql($table));
            }
            catch( Throwable $e )
            {
                // Another concurrent request may have created the table in the
                // meantime; only re-throw if it still does not exist.
                if( ! self::tableExists($table) )
                {
                    throw $e;
                }
            }
        }

        self::$tablePrepared = true;
    }

    /**
     * Checks whether the given table already exists, using the active
     * database driver's own catalog. DBTool::listTables() is not used
     * directly for oracle/odbc because its generic fallback ('SHOW TABLES')
     * is mysqli-only syntax, and neither driver has an override for it in
     * ZN, so it would error out against them:
     * - Oracle has a real queryable catalog (USER_TABLES), used directly.
     * - MS Access (odbc) has no SQL-queryable catalog at all, so a
     *   lightweight read of the table itself is attempted instead; an
     *   error means the table does not exist yet.
     *
     * @param string $table
     *
     * @return bool
     */
    protected static function tableExists(string $table) : bool
    {
        switch( self::getDbDriver() )
        {
            case 'oracle':

                $rows = DB::query("SELECT TABLE_NAME FROM USER_TABLES WHERE TABLE_NAME = '" . strtoupper($table) . "'")->resultArray();

                return ! empty($rows);

            case 'odbc':

                try
                {
                    DB::query('SELECT COUNT(*) FROM [' . $table . ']');

                    return true;
                }
                catch( Throwable $e )
                {
                    return false;
                }

            default:

                return in_array($table, DBTool::listTables());
        }
    }

    /**
     * protected close process
     */
    protected static function closeProcess($pid)
    {
        return stripos(php_uname('s'), 'win') > -1 ? exec("taskkill /F /T /PID $pid") : exec("kill -9 $pid");
    }
}
