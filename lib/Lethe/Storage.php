<?php
namespace Lethe;

/**
* Lethe\Storage - basic filesystem operations, copy/delete/create files and directories
* @author Jan Prochazka, prochor666 <prochor666@gmail.com>
*/
class Storage
{
    /**
    * @ignore
    */
    final public function __construct(){}

    /**
    * Open base dir effect, can we read?
    * @param string $path
    * @return bool
    */
    public static function canRead($path)
    {
        return @is_readable($path);
    }

    /**
    * Open base dir effect, can we write?
    * @param string $path
    * @return bool
    */
    public static function canWrite($path)
    {
        return @is_readable($path) && @is_writable($path);
    }

    /**
    * Copy file
    * @param string $pathFrom
    * @param string $pathTo
    * @return bool
    */
    public static function copyFile($pathFrom, $pathTo)
    {
        if (!self::deletionPath($pathFrom) || !self::isFile($pathFrom)
            || !self::transferTarget($pathTo) || file_exists($pathTo) || is_link($pathTo)) { return false; }
        $stat = lstat($pathFrom);
        if (($stat['nlink'] ?? 1)>1) { return false; }
        $input = fopen($pathFrom, 'rb');
        if ($input === false) { return false; }
        $output = @fopen($pathTo, 'xb');
        if ($output === false) { fclose($input); return false; }
        try {
            if (!chmod($pathTo, self::defaultFilePermission())) { return false; }
            $copied = stream_copy_to_stream($input, $output);
            return $copied !== false && $copied === filesize($pathFrom) && fflush($output);
        } finally { fclose($input); fclose($output); }
    }

    /**
    * Rename/move file
    * @param string $pathFrom
    * @param string $pathTo
    * @return bool
    */
    public static function moveFile($pathFrom, $pathTo)
    {
        if(self::canRead($pathFrom) && self::canWrite(dirname($pathTo)) && self::isFile($pathFrom))
        {
            return rename($pathFrom, $pathTo);
        }

        return false;
    }

    /**
    * Delete file
    * @param string $path
    * @return bool
    */
    public static function deleteFile($path)
    {
        if( self::canWrite($path) && self::isFile($path) )
        {
            // The file can disappear between the checks above and unlink().
            // Only that harmless race is handled here; forward all other warnings.
            $previousHandler = null;
            $previousHandler = set_error_handler(function ($level, $message, $file, $line, $context = []) use ($path, &$previousHandler) {
                clearstatcache(true, $path);
                if ($level === E_WARNING && strpos($message, 'No such file or directory') !== false
                    && !file_exists($path) && !is_link($path)) {
                    return true;
                }
                if ($previousHandler !== null) {
                    return call_user_func($previousHandler, $level, $message, $file, $line, $context);
                }
                return false;
            }, E_WARNING);
            try {
                return unlink($path);
            } finally {
                restore_error_handler();
            }
        }

        return false;
    }

    /**
    * Read file content
    * @param string $path
    * @return string|bool
    */
    public static function getFileData($path = null)
    {
        return self::canRead($path) && ( self::isFile($path) || self::isLink($path) ) ? file_get_contents($path): false;
    }

    /**
    * Create file with content defined in $data
    * @param string $path
    * @param string $data
    * @return int|bool
    */
    public static function putFile($path = null, $data = null)
    {
        $res = false;

        if( self::canWrite(dirname($path)) && !self::isDir($path) )
        {
            $res = file_put_contents($path, $data);
            umask(0000);
            chmod($path, self::defaultFilePermission());
        }

        return $res;
    }

    /**
    * Check file
    * @param string $path
    * @return bool
    */
    public static function isFile($path)
    {
        return self::canRead($path) &&  file_exists($path) && is_file($path) ? true: false;
    }

    /**
    * Check symlink
    * @param string $path
    * @return bool
    */
    public static function isLink($path)
    {
        return self::canRead($path) && file_exists($path) && is_link($path) ? true: false;
    }

    /**
    * File, symlink or directory information
    * @param string $path
    * @return array|bool
    */
    public static function fileInfo($path)
    {
        return self::canRead($path) && self::isFile($path) ? lstat($path): stat($path);
    }

    /**
    * File extension, it's not checking with file_exists!
    * @param string $path
    * @return string
    */
    public static function extension($path)
    {
        return pathinfo($path, PATHINFO_EXTENSION);
    }

    /**
    * File extension alias of @self::extension
    * @param string $path
    * @return string
    */
    public static function ext($path)
    {
        return self::extension($path);
    }

    /**
    * File name without extension, it's not checking with file_exists!
    * @param string $path
    * @return string
    */
    public static function fileNameOnly($path)
    {
        if(version_compare(PHP_VERSION, '5.2.0', '>='))
        {
            return pathinfo($path, PATHINFO_FILENAME);
        }

        $f = explode('.', $path);
        $ext = array_pop($f);

        return trim(implode('.', $f));
    }

    /**
    * Directory test
    * @param string $path
    * @return bool
    */
    public static function isDir($path)
    {
        return self::canRead($path) && file_exists($path) && is_dir($path) ? true: false;
    }

    /**
    * Create directory
    * @param string $path
    * @return bool
    */
    public static function makeDir($path)
    {
        $stat = false;

        if(!self::isDir($path))
        {
            umask(0000);
            $stat = mkdir($path, self::defaultDirPermission(), true);
        }

        return $stat;
    }

    /**
    * Rename/move directory
    * @param string $pathFrom
    * @param string $pathTo
    * @return bool
    */
    public static function moveDir($pathFrom, $pathTo)
    {
        $plan = [];
        if (!self::deletionTree($pathFrom, $plan) || !self::transferTarget($pathTo)
            || !is_dir(dirname($pathTo)) || file_exists($pathTo) || is_link($pathTo)) { return false; }
        $from = str_replace('\\', '/', realpath($pathFrom)).'/';
        $to = str_replace('\\', '/', realpath(dirname($pathTo))).'/'.basename($pathTo).'/';
        if (DIRECTORY_SEPARATOR === '\\') { $from = strtolower($from); $to = strtolower($to); }
        if (strpos($to, $from) === 0) { return false; }
        return rename($pathFrom, $pathTo);
    }

    /**
    * Delete directory, recursive
    * @param string $path
    * @return bool
    */
    public static function deleteDir($path)
    {
        $plan = [];
        // Validate the complete tree before deleting its first entry.
        if (!self::deletionTree($path, $plan)) { return false; }
        foreach ($plan as $entry) {
            if (!self::deletionPath($entry[0])) { return false; }
            if ($entry[1] ? !rmdir($entry[0]): !self::deleteFile($entry[0])) { return false; }
        }
        return true;
    }

    private static function deletionPath($path)
    {
        clearstatcache(true, $path);
        $real = realpath($path);
        if ($real === false || is_link($path)) { return false; }
        $expected = preg_replace('~/+~', '/', str_replace('\\', '/', $path));
        if (!preg_match('~^(?:/|[A-Za-z]:/)~', $expected)) {
            $expected = str_replace('\\', '/', getcwd()).'/'.$expected;
        }
        $expected = str_replace('/./', '/', $expected);
        $expected = preg_replace('~/\.$~', '', $expected);
        if (!preg_match('~^(?:[A-Za-z]:)?/$~', $expected)) { $expected = rtrim($expected, '/'); }
        $actual = str_replace('\\', '/', $real);
        return DIRECTORY_SEPARATOR === '\\' ? strcasecmp($expected, $actual) === 0: $expected === $actual;
    }

    private static function deletionTree($path, &$plan)
    {
        if (!self::deletionPath($path) || !self::isDir($path)) { return false; }
        $entries = scandir($path);
        if ($entries === false) { return false; }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') { continue; }
            $child = $path.'/'.$entry;
            if (!self::deletionPath($child)) { return false; }
            if (is_dir($child)) {
                if (!self::deletionTree($child, $plan)) { return false; }
            } elseif (self::isFile($child)) {
                $plan[] = [$child, false];
            } else { return false; }
        }
        $plan[] = [$path, true];
        return true;
    }

    /**
    * List directory [experimental]
    * @param string $path
    * @param bool $recursive
    * @return array
    */
    public static function listDir($path, $recursive = true)
    {
        $stat = ['dirs' => [], 'files' => []];

        if(self::isDir($path))
        {
            $handle = opendir($path);

            while(false !== ( $o = readdir($handle)))
            {
                if(( $o != '.' ) && ( $o != '..' ))
                {
                    if(self::isDir($path . '/' . $o))
                    {
                        $stat['dirs'][$o] = [
                            'path' => $path. '/' . $o,
                            'info' => self::fileInfo( $path. '/' . $o )
                        ];

                        if($recursive === true)
                        {
                            $stat['dirs'][$o]['subdirs'] = self::listDir( $path . '/' . $o, $recursive);
                        }

                    }else{
                        $stat['files'][$o] = [
                            'path' => $path. '/' . $o,
                            'info' => self::fileInfo( $path. '/' . $o )
                        ];
                    }
                }
            }
            closedir($handle);
        }

        ksort($stat['dirs']);
        ksort($stat['files']);

        return $stat;
    }

    /**
    * Copy directory [experimental]
    * @param string $pathFrom
    * @param string $pathTo
    * @return bool
    */
    private static function transferTarget($path)
    {
        if (!is_string($path) || $path === '' || is_link($path)) { return false; }
        if (file_exists($path)) { return self::deletionPath($path); }
        $parent = dirname($path);
        return $parent !== $path && self::transferTarget($parent)
            && basename($path) !== '.' && basename($path) !== '..';
    }

    private static function transferLocation($path)
    {
        $tail = [];
        while (!file_exists($path)) {
            $tail[] = basename($path);
            $path = dirname($path);
        }
        return str_replace('\\', '/', realpath($path)).($tail ? '/'.implode('/', array_reverse($tail)): '');
    }

    private static function transferDirectory($path)
    {
        if (is_dir($path)) { return self::deletionPath($path); }
        if (!self::transferTarget($path) || !self::transferDirectory(dirname($path))) { return false; }
        return mkdir($path, self::defaultDirPermission());
    }

    public static function copyDir($pathFrom, $pathTo)
    {
        $plan = [];
        if (!self::deletionTree($pathFrom, $plan) || !self::transferTarget($pathTo)
            || (file_exists($pathTo) && !is_dir($pathTo))) { return false; }
        $realFrom = str_replace('\\', '/', realpath($pathFrom));
        $absoluteTo = self::transferLocation($pathTo);
        $comparisonFrom = $realFrom.'/'; $comparisonTo = rtrim($absoluteTo, '/').'/';
        if (DIRECTORY_SEPARATOR === '\\') { $comparisonFrom = strtolower($comparisonFrom); $comparisonTo = strtolower($comparisonTo); }
        if (strpos($comparisonTo, $comparisonFrom) === 0) { return false; }
        // Preserve merging into existing directories, but never overwrite files.
        foreach ($plan as $entry) {
            $to = rtrim($pathTo, '/\\').substr($entry[0], strlen(rtrim($pathFrom, '/\\')));
            if (!self::transferTarget($to) || (!$entry[1] && file_exists($to))
                || ($entry[1] && file_exists($to) && !is_dir($to))) { return false; }
            if (!$entry[1] && (lstat($entry[0])['nlink'] ?? 1)>1) { return false; }
        }
        foreach (array_reverse($plan) as $entry) {
            $to = rtrim($pathTo, '/\\').substr($entry[0], strlen(rtrim($pathFrom, '/\\')));
            if (!self::deletionPath($entry[0]) || !self::transferTarget($to)) { return false; }
            if ($entry[1]) {
                if (!self::transferDirectory($to)) { return false; }
            } elseif (!self::copyFile($entry[0], $to)) { return false; }
        }
        return true;
    }

    /**
    * Check directory ??????
    * @param string $path
    * @return bool
    */
    public static function isEmptyDir($path)
    {
        $dir = $path;

        return ( self::isDir($dir) && ($files = @scandir($dir)) && count($files) <= 2);
    }

    /**
    * Check permission
    * @param string $path
    * @return int|string|bool
    */
    public static function permission($path)
    {
        return self::canRead($path) ? substr(sprintf('%o', fileperms($path)), -4): false;
    }

    /**
    * Set permission $perm is octal int (0777 NOT 777)
    * @param string $path
    * @param int $perm
    * @return bool
    */
    public static function permissionChange($path, $perm = 0644)
    {
        $f = $path;
        if( self::canWrite($f) )
        {
            umask(0000);
            return chmod($f, $perm);
        }

        return false;
    }

    /**
    * Returns directory permission
    * @return int
    */
    protected static function defaultDirPermission()
    {
        return Config::query('system/directoryPermission')===false ? 0755: Config::query('system/directoryPermission');
    }

    /**
    * Set permission $perm is octal int (0777 NOT 777)
    * @param string $path
    * @param int $perm
    * @return bool
    */
    protected static function defaultFilePermission()
    {
        return Config::query('system/filePermission')===false ? 0644: Config::query('system/filePermission');
    }

    /**
    * Downloads file data from specified path to local file
    * Returns -1 on fail
    * @param string $pathFrom
    * @param string $pathTo
    * @return int
    */
    public static function downloadFile($pathFrom, $pathTo)
    {
        $chunksize = 4*(1024*1024); // 4M default

        try {
            // parse_url() parse host, path, etc.
            $parts = parse_url($pathFrom);
            $scheme = Tools::chef($parts, 'scheme', 'http');
            $host = Tools::chef($parts, 'host', '');
            $path = Tools::chef($parts, 'path', '');
            $query = Tools::chef($parts, 'query', '');
            $port = Tools::chef($parts, 'port', 0);
            $port = $port === 0 ? ( $scheme == 'https' ? 443: 80 ): $port;

            $hs = $scheme == 'https' ? 'ssl://': '';

            $i_handle = fsockopen($hs.$host, $port, $errstr, $errcode, 5);
            $o_handle = fopen($pathTo, 'wb');

            if ($i_handle == false || $o_handle == false)
            {
                return -1;
            }

            if ( mb_strlen($query)>0 )
            {
                $path .= '?' . $query;
            }

            // Send http request to remote server

            //$request = $scheme == 'https' ? "GET ".$path." HTTPS/1.1\r\n": "GET ".$path." HTTP/1.1\r\n";
            $request = "GET ".$path." HTTP/1.1\r\n";
            $request .= "Host: ".$host."\r\n";
            $request .= "User-Agent: Mozilla/5.0\r\n";
            $request .= "Keep-Alive: 115\r\n";
            $request .= "Connection: keep-alive\r\n\r\n";

            fwrite($i_handle, $request);

            // Read headers from remote server
            $headers = [];

            while(!feof($i_handle))
            {
                $line = fgets($i_handle);
                if ($line == "\r\n") break;
                $headers[] = $line;
            }

            // Look for the Content-Length header, and get the size of remote file
            $length = 0;

            foreach($headers as $header)
            {
                if (stripos($header, 'Content-Length:') === 0)
                {
                    $length = (int)str_replace('Content-Length: ', '', $header);
                    break;
                }
            }

            // Read remote file, and store it to the local file one chunk at a time.
            $bytesTotal = 0;

            while(!feof($i_handle))
            {
                $buf = '';
                $buf = fread($i_handle, $chunksize);
                $bytes = fwrite($o_handle, $buf);

                if ($bytes == false)
                {
                    return false;
                }

                $bytesTotal += $bytes;

                // Reading until reach the conent length
                if($bytesTotal >= $length)
                {
                    break;
                }
            }

            fclose($i_handle);
            fclose($o_handle);

            self::permissionChange($pathTo, self::defaultFilePermission());

        }catch(Exception $e)
        {
            $bytesTotal = -1;
        }

        return $bytesTotal;
    }
}
