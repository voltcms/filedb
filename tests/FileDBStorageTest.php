<?php

use PHPUnit\Framework\TestCase;
use VoltCMS\FileDB\FileDB;

/**
 * What happens on disk: complete files only, one writer at a time, and a file
 * that cannot be read does not get in the way of the others.
 */
class FileDBStorageTest extends TestCase
{
    private const DB_DIRECTORY = 'testdata/storage';

    private FileDB $db;
    private string $errorLog;

    protected function setUp(): void
    {
        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'filedb');
        $this->db = new FileDB(self::DB_DIRECTORY);
        $this->db->deleteAll();
    }

    protected function tearDown(): void
    {
        $this->db->deleteAll();
        unlink($this->errorLog);
    }

    private static function file(string $id): string
    {
        return self::DB_DIRECTORY . '/' . $id . '.json';
    }

    /** Runs $call and returns what it wrote to the error log. */
    private function errorLogOf(callable $call): string
    {
        $previous = (string) ini_set('error_log', $this->errorLog);
        try {
            $call();
        } finally {
            ini_set('error_log', $previous);
        }
        return (string) file_get_contents($this->errorLog);
    }

    /** Starts a second process that runs $code with a $db on the directory. */
    private static function start(string $code)
    {
        $code = 'require "vendor/autoload.php"; $db = new VoltCMS\FileDB\FileDB(' . var_export(self::DB_DIRECTORY, true) . '); ' . $code;
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes);
        return [$process, $pipes[1]];
    }

    public function testAnUpdateReplacesTheFile(): void
    {
        $id = $this->db->create(['name' => 'before']);
        $before = file_get_contents(self::file($id));
        $handle = fopen(self::file($id), 'r');
        $this->db->update($id, ['name' => 'after']);

        $this->assertSame($before, stream_get_contents($handle));
        $this->assertSame('after', $this->db->read($id)[0]['name']);
        fclose($handle);
    }

    public function testAFailedWriteLeavesTheOldFileAndNothingElse(): void
    {
        $id = $this->db->create(['name' => 'before']);
        $files = scandir(self::DB_DIRECTORY);
        try {
            $this->db->update($id, ['name' => "\xff"]);
            $this->fail('JSON cannot hold this');
        } catch (RuntimeException) {
        }

        $this->assertSame('before', $this->db->read($id)[0]['name']);
        $this->assertSame($files, scandir(self::DB_DIRECTORY));
    }

    public function testNoTemporaryFileIsLeftBehind(): void
    {
        $id = $this->db->create(['name' => 'a']);
        $this->db->update($id, ['name' => 'b']);

        $this->assertSame(['.', '..', '.filedb.lock', $id . '.json'], scandir(self::DB_DIRECTORY));
    }

    public function testAnUpdateKeepsThePermissionsOfTheFile(): void
    {
        $id = $this->db->create(['name' => 'a']);
        chmod(self::file($id), 0600);
        $this->db->update($id, ['name' => 'b']);
        clearstatcache();

        $this->assertSame(0600, fileperms(self::file($id)) & 0777);
    }

    public function testOneDamagedFileDoesNotHideTheOthers(): void
    {
        $id = $this->db->create(['name' => 'good']);
        foreach (['empty' => '', 'truncated' => '{"name": "go', 'scalar' => '5'] as $name => $content) {
            file_put_contents(self::file($name), $content);
        }
        $log = $this->errorLogOf(function () use ($id): void {
            $this->assertSame([$id], array_column($this->db->readAll(), '_id'));
            $this->assertCount(1, $this->db->read(null, ['name' => 'good']));
            $this->assertCount(1, $this->db->find('name', 'good'));
        });

        // Named once, not at each lookup.
        $this->assertSame(3, substr_count($log, self::DB_DIRECTORY));
        $this->assertSame(['empty', 'scalar', 'truncated'], array_keys($this->db->findDamaged()));
    }

    public function testNothingIsDamagedNormally(): void
    {
        $this->db->create(['name' => 'good']);

        $this->assertSame([], $this->db->findDamaged());
    }

    public function testReadingADamagedFileByIdFails(): void
    {
        file_put_contents(self::file('broken'), '{');

        $this->expectException(RuntimeException::class);
        $this->db->read('broken');
    }

    public function testDamagedFilesCanBeDeleted(): void
    {
        file_put_contents(self::file('one'), '{');
        file_put_contents(self::file('two'), '');
        $this->db->delete('one');
        $this->assertFileDoesNotExist(self::file('one'));
        $this->db->create(['name' => 'good']);
        $this->db->deleteAll();

        $this->assertSame([], glob(self::DB_DIRECTORY . '/*.json'));
    }

    public function testDirectoryNamesMayContainBrackets(): void
    {
        $directory = 'testdata/site[1]';
        $db = new FileDB($directory);
        $db->create(['name' => 'a']);
        $this->assertCount(1, $db->readAll());
        $db->deleteAll();

        $this->assertSame([], $db->readAll());
    }

    public function testTimestampsAreIntegers(): void
    {
        $before = time();
        $id = $this->db->create(['name' => 'a']);
        $this->db->setReadonly($id, false);
        $data = $this->db->read($id)[0];

        $this->assertIsInt($data['_created']);
        $this->assertIsInt($data['_modified']);
        $this->assertGreaterThanOrEqual($before, $data['_created']);
        $this->assertLessThanOrEqual(time(), $data['_modified']);
    }

    public function testParallelUpdatesAreAllKept(): void
    {
        $id = $this->db->create(['name' => 'a']);
        $running = [];
        foreach (range(1, 4) as $number) {
            $running[] = self::start('for ($i = 0; $i < 25; $i++) { $db->update("' . $id . '", ["p' . $number . '_$i" => 1]); }');
        }
        foreach ($running as [$process, $output]) {
            stream_get_contents($output);
            $this->assertSame(0, proc_close($process));
        }

        $this->assertCount(100, preg_grep('/^p\d_\d+$/', array_keys($this->db->read($id)[0])));
    }

    public function testExclusiveKeepsOtherWritersOut(): void
    {
        $id = $this->db->create(['count' => 0]);
        $running = [];
        foreach (range(1, 4) as $number) {
            $running[] = self::start('for ($i = 0; $i < 25; $i++) { $db->exclusive(function () use ($db) { $db->update("' . $id . '", ["count" => $db->read("' . $id . '")[0]["count"] + 1]); }); }');
        }
        foreach ($running as [$process, $output]) {
            stream_get_contents($output);
            $this->assertSame(0, proc_close($process));
        }

        $this->assertSame(100, $this->db->read($id)[0]['count']);
    }

    public function testExclusiveCanBeNestedAcrossInstances(): void
    {
        $other = new FileDB(self::DB_DIRECTORY . '/');
        $id = $this->db->exclusive(fn(): string => $other->exclusive(fn(): string => $this->db->create(['name' => 'a'])));

        $this->assertSame('a', $other->read($id)[0]['name']);
    }

    public function testExclusiveLetsGoAfterAnException(): void
    {
        try {
            $this->db->exclusive(fn() => throw new LogicException());
        } catch (LogicException) {
        }
        [$process, $output] = self::start('echo $db->create(["name" => "a"]);');
        $id = stream_get_contents($output);
        proc_close($process);

        $this->assertCount(1, $this->db->read($id));
    }
}
