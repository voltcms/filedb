# VoltCMS FileDB

Flat file DB based on JSON files: one directory per collection, one file per record. PHP 8.1 or later.

```php
use VoltCMS\FileDB\FileDB;

$db = new FileDB('/path/outside/of/the/web/root/users');

$id = $db->create(['name' => 'Jane', 'city' => 'Berlin']);
$db->update($id, ['city' => 'Hamburg']);         // keeps the attributes it does not name
$db->read($id);                                  // [record], or [] when there is none
$db->readAll();
$db->find('name', 'jane');                       // exact, ignoring case
$db->find('name', 'Jane', true);                 // exact, with case
$db->read(null, ['name' => 'Ja*']);              // search with wildcards
$db->setReadonly($id, true);                     // update() and delete() leave the record alone
$db->delete($id);
$db->deleteAll();
```

- **Records** are arrays. `_id` (a UUID), `_created` and `_modified` (Unix time) are managed by FileDB, and other names that
  start with `_` are not stored. Whitespace around strings is removed.
- **`find()` or search?** Use `find()` for a value that comes from outside. In the search of `read()`, `*` is a wildcard.
- **IDs become file names.** Check an ID that comes from outside before passing it on.
- **Changing a record.** Each call that writes locks the directory (`.filedb.lock`). To read a record, change it and write it back
  without losing what another process writes in between, put all of it into one lock:

  ```php
  $db->exclusive(function () use ($db, $id): void {
      $count = $db->read($id)[0]['count'];
      $db->update($id, ['count' => $count + 1]);
  });
  ```
- **Files are replaced in one step.** A reader sees the old or the new record, never half of one, and a write that fails leaves
  the old one.
- **A damaged file** does not stop the others. `readAll()`, `find()` and the search skip it and name it in the error log;
  `read($id)` fails with a `RuntimeException`. What such a file held is unknown, so check `findDamaged()` before you rely on the
  absence of a record, for instance before handing out a unique name.

## Upgrading from 2.x to 3.0

Stored files stay as they are.

- PHP 8.1 or later is required.
- `readAll()`, the search and `deleteAll()` no longer throw when a file is damaged; see above. `delete()` and `deleteAll()` remove
  damaged files.
- `create()` and `update()` replace the file instead of writing into it, so the directory itself must be writable, on a file system
  that supports locks.
- Each directory now holds a `.filedb.lock` file, which is no record and needs no backup.

## Tests

```bash
composer install && composer test
```
