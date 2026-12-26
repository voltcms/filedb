<?php

use PHPUnit\Framework\TestCase;
use VoltCMS\FileDB\FileDB;

/**
 * What happens on disk: a file that cannot be read does not get in the way of
 * the others.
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
}
