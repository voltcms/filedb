<?php

namespace VoltCMS\FileDB;

/**
 * Flat file DB based on JSON files
 */
class FileDB
{

    const ATTRIBUTE_ID = '_id';
    const ATTRIBUTE_CREATED = '_created';
    const ATTRIBUTE_MODIFIED = '_modified';
    const ATTRIBUTE_READONLY = '_readonly';
    const FILE_EXT_JSON = '.json';
    private const FILE_LOCK = '.filedb.lock';

    private $directory;

    /** @var array<string, int> How often this process holds the lock, by lock file */
    private static array $depth = [];

    /** @var array<string, true> Damaged files that are in the error log already */
    private array $reported = [];

    /**
     * @param string $directory Directory
     */
    public function __construct(string $directory)
    {
        // check if directory is existing
        if (!is_dir($directory)) {
            if (!mkdir($directory, 0755, true)) {
                throw new \Exception("Directory " . $directory . " cannot be created");
            }
        } elseif (!is_writable($directory)) {
            throw new \Exception("Directory " . $directory . " is not writeable");
        }
        $this->directory = $directory;
    }

    /**
     * @param array $data Data
     */
    public function create(array $data): string
    {
        $created = time();
        $id = UUID::generate();
        $data = self::removePrivateFields($data);
        $data[self::ATTRIBUTE_ID] = $id;
        $data[self::ATTRIBUTE_CREATED] = $created;
        $data[self::ATTRIBUTE_MODIFIED] = $created;
        $this->exclusive(fn() => $this->writeFile($id, $data));
        return $id;
    }

    /**
     * Run $callback while no other process writes to this directory, and return
     * its result. Every method that writes does so by itself; use it to read a
     * record, change it and write it back without losing what somebody else
     * writes in between. Calls may be nested. Reading needs no lock, as a file is
     * always complete.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function exclusive(callable $callback): mixed
    {
        // By real path: a second instance on the same directory must not wait
        // for the first one.
        $file = (realpath($this->directory) ?: $this->directory) . DIRECTORY_SEPARATOR . self::FILE_LOCK;
        $handle = null;
        if (!isset(self::$depth[$file])) {
            $handle = fopen($file, 'c');
            if ($handle === false || !flock($handle, LOCK_EX)) {
                throw new \RuntimeException('Unable to lock directory: ' . $this->directory);
            }
        }
        self::$depth[$file] = (self::$depth[$file] ?? 0) + 1;
        try {
            return $callback();
        } finally {
            self::$depth[$file]--;
            if ($handle !== null) {
                unset(self::$depth[$file]);
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }
    }

    /**
     * @param ?string $id Unique ID
     * @param ?array $search_data Data
     */
    public function read(?string $id = null, ?array $search_data = null): array
    {
        $result = [];
        if (!empty($id)) {
            $files = [$this->directory . DIRECTORY_SEPARATOR . $id . self::FILE_EXT_JSON];
            return $this->readFiles($files);
        } elseif (!empty($search_data)) {
            // TODO performance, multi search array
            $temp_search_data = [];
            foreach ($search_data as $key => $value) {
                if (!is_string($key) || !is_string($value)) {
                    continue;
                }
                $key = trim($key);
                $value = trim($value);
                if (empty($key) || empty($value)) {
                    continue;
                }
                $temp_search_data[$key] = $value;
            }
            $search_data = $temp_search_data;
            if (empty($search_data)) {
                return [];
            }
            $files = $this->readAll();
            foreach ($files as $file) {
                $matched = true;
                foreach ($search_data as $search_key => $search_value) {
                    if (!array_key_exists($search_key, $file) || !self::matchesSearchValue($file[$search_key], $search_value)) {
                        $matched = false;
                        break;
                    }
                }
                if ($matched) {
                    $result[] = $file;
                }
            }
        }
        return $result;
    }

    /**
     * Find the records whose attribute is exactly this value. Unlike the search
     * of read(), '*' has no special meaning, so the value may come from anywhere.
     * Whitespace around it does not count, as it is not stored either.
     *
     * @param string $attribute Name of the attribute
     * @param string $value Value of the attribute
     * @param bool $caseSensitive Whether upper and lower case differ
     * @return array[] Records
     */
    public function find(string $attribute, string $value, bool $caseSensitive = false): array
    {
        $value = trim($value);
        $result = [];
        foreach ($this->readAll() as $data) {
            $candidate = $data[$attribute] ?? null;
            if ($value === '' || !is_scalar($candidate)) {
                continue;
            }
            $candidate = (string) $candidate;
            if ($caseSensitive ? $candidate === $value : strcasecmp($candidate, $value) === 0) {
                $result[] = $data;
            }
        }
        return $result;
    }

    /**
     * Read all records. A file that cannot be read is skipped and named in the
     * error log once; findDamaged() returns them.
     */
    public function readAll(): array
    {
        $damaged = [];
        $result = $this->readDirectory($damaged);
        $this->reported = array_intersect_key($this->reported, $damaged);
        foreach (array_diff_key($damaged, $this->reported) as $id => $message) {
            $this->reported[$id] = true;
            error_log('FileDB: skipping a damaged record. ' . $message);
        }
        return $result;
    }

    /**
     * Find the files readAll(), find() and the search of read() skip, because
     * they are empty, truncated or otherwise not readable. What they held is
     * unknown: check this before relying on the absence of a record.
     *
     * @return array<string, string> What is wrong with them, by ID
     */
    public function findDamaged(): array
    {
        $damaged = [];
        $this->readDirectory($damaged);
        return $damaged;
    }

    /**
     * @param string $id Unique ID
     * @param array $data Data
     */
    public function update(string $id, array $data): string
    {
        return $this->exclusive(function () use ($id, $data): string {
            $file = $this->directory . DIRECTORY_SEPARATOR . $id . self::FILE_EXT_JSON;
            if (is_file($file)) {
                $file_data = $this->readFile($file);
                if (!self::isReadonly($file_data)) {
                    $data = self::removePrivateFields($data);
                    $data = array_merge($file_data, $data);
                    $data[self::ATTRIBUTE_MODIFIED] = time();
                    $this->writeFile($id, $data);
                }
            }
            return $id;
        });
    }

    /**
     * @param string $id Unique ID
     */
    public function delete(string $id): void
    {
        $files = [$this->directory . DIRECTORY_SEPARATOR . $id . self::FILE_EXT_JSON];
        $this->exclusive(fn() => $this->deleteFiles($files));
    }

    /**
     * Delete all records, damaged ones included.
     */
    public function deleteAll(): void
    {
        $this->exclusive(fn() => $this->deleteFiles($this->listFiles()));
    }

    /**
     * @param string $id Unique ID
     * @param bool $readonly Readonly state
     */
    public function setReadonly(string $id, bool $readonly): string
    {
        return $this->exclusive(function () use ($id, $readonly): string {
            $file = $this->directory . DIRECTORY_SEPARATOR . $id . self::FILE_EXT_JSON;
            if (is_file($file)) {
                $data = $this->readFile($file);
                $data[self::ATTRIBUTE_READONLY] = $readonly;
                $data[self::ATTRIBUTE_MODIFIED] = time();
                $this->writeFile($id, $data);
            }
            return $id;
        });
    }

    /**
     * Writes to a temporary file that takes the place of the record once it is
     * complete: a reader never sees half a record, and a write that fails leaves
     * the old one. To be called with the lock held.
     */
    private function writeFile(string $id, array $data): void
    {
        $file = $this->directory . DIRECTORY_SEPARATOR . $id . self::FILE_EXT_JSON;
        ksort($data);
        // todo trim array
        array_walk_recursive($data, function (&$v) {
            if (is_string($v)) {
                $v = trim($v);
            }
        });
        // $data = self::array_walk_recursive_delete($data, function ($value, $key) {
        //     if (is_array($value)) {
        //         return empty($value);
        //     }
        //     // return ($value === null);
        //     return empty($value);
        // });
        $json = json_encode($data, JSON_PRETTY_PRINT);
        if ($json === false) {
            throw new \RuntimeException('Unable to encode JSON for file: ' . $file);
        }
        // Hidden, so that a crash does not leave something that looks like a
        // record; the next write of this record uses it again.
        $temporary_file = $this->directory . DIRECTORY_SEPARATOR . '.' . $id . '.tmp';
        try {
            $this->writeCompletely($temporary_file, $json, is_file($file) ? fileperms($file) & 0777 : null);
            if (!rename($temporary_file, $file)) {
                throw new \RuntimeException('Unable to write file: ' . $file);
            }
        } catch (\Throwable $e) {
            @unlink($temporary_file);
            throw $e;
        }
        clearstatcache(true, $file);
    }

    private function writeCompletely(string $file, string $content, ?int $permissions): void
    {
        $handle = fopen($file, 'w');
        if ($handle === false) {
            throw new \RuntimeException('Unable to write file: ' . $file);
        }
        if ($permissions !== null) {
            chmod($file, $permissions);
        }
        // Synced, so that after a power failure the new name does not belong to
        // an empty file.
        $written = fwrite($handle, $content) === strlen($content) && fsync($handle);
        fclose($handle);
        if (!$written) {
            throw new \RuntimeException('Unable to write file: ' . $file);
        }
    }

    /**
     * The files of all records in alphabetical order. Not glob(), which takes
     * brackets in the name of the directory for a pattern.
     */
    private function listFiles(): array
    {
        $names = scandir($this->directory);
        if ($names === false) {
            throw new \RuntimeException('Unable to read directory: ' . $this->directory);
        }
        $files = [];
        foreach ($names as $name) {
            if (str_ends_with($name, self::FILE_EXT_JSON) && !str_starts_with($name, '.')) {
                $files[] = $this->directory . DIRECTORY_SEPARATOR . $name;
            }
        }
        return $files;
    }

    /**
     * @param array<string, string> $damaged Receives the files that cannot be read
     */
    private function readDirectory(array &$damaged): array
    {
        $result = [];
        foreach ($this->listFiles() as $file) {
            try {
                array_push($result, ...$this->readFiles([$file]));
            } catch (\RuntimeException $e) {
                // Another process may just have deleted it.
                clearstatcache(true, $file);
                if (is_file($file)) {
                    $damaged[basename($file, self::FILE_EXT_JSON)] = $e->getMessage();
                }
            }
        }
        return $result;
    }

    private function readFiles(array $files): array
    {
        $result = [];
        foreach ($files as $file) {
            if (is_file($file)) {
                $result[] = $this->readFile($file);
            }
        }
        return $result;
    }

    private function readFile($file): array
    {
        $json = @file_get_contents($file);
        if ($json === false) {
            throw new \RuntimeException('Unable to read file: ' . $file);
        }

        $data = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \RuntimeException('Invalid JSON in file: ' . $file . ' - ' . json_last_error_msg());
        }
        if (!is_array($data)) {
            throw new \RuntimeException('JSON root must be an object or array in file: ' . $file);
        }

        return $data;
    }

    private function deleteFiles(array $files)
    {
        foreach ($files as $file) {
            if (is_file($file)) {
                try {
                    $readonly = self::isReadonly($this->readFile($file));
                } catch (\RuntimeException) {
                    // Nothing can be read from it, so there is nothing to keep.
                    $readonly = false;
                }
                if (!$readonly) {
                    unlink($file);
                }
            }
        }
    }

    private static function isReadonly($data): bool
    {
        if (array_key_exists('_readonly', $data) && $data['_readonly']) {
            return true;
        }
        return false;
    }

    private static function removePrivateFields(array $data): array
    {
        foreach ($data as $key => $value) {
            if (str_starts_with($key, '_')) {
                unset($data[$key]);
            }
        }
        return $data;
    }

    private static function matchesSearchValue($value, string $search_value): bool
    {
        if (!is_scalar($value)) {
            return false;
        }

        $value = (string)$value;

        if (str_starts_with($search_value, '*') && str_ends_with($search_value, '*') && strlen($search_value) > 2) {
            return stripos($value, substr($search_value, 1, -1)) !== false;
        }
        if (str_starts_with($search_value, '*') && strlen($search_value) > 1) {
            return stripos($value, substr($search_value, 1)) !== false;
        }
        if (str_ends_with($search_value, '*') && strlen($search_value) > 1) {
            return stripos($value, substr($search_value, 0, -1)) !== false;
        }

        return strlen($search_value) > 0 && strcasecmp($value, $search_value) === 0;
    }

    // private static function array_walk_recursive_delete(array &$array, callable $callback, $userdata = null)
    // {
    //     foreach ($array as $key => &$value) {
    //         if (is_array($value)) {
    //             $value = self::array_walk_recursive_delete($value, $callback, $userdata);
    //         }
    //         if ($callback($value, $key, $userdata)) {
    //             unset($array[$key]);
    //         }
    //     }
    //     return $array;
    // }

}
