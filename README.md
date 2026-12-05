# depage-tasks

**A background task queue for PHP tasks.**

depage-tasks runs work in the background. A task is a row in the database with
subtasks hanging below it; each subtask is a piece of PHP. A runner picks up the
subtasks that are due, runs them and records what happened, so a long job
survives a restart and can be retried.

## Features

- **Tasks and subtasks.** A task holds subtasks, each with a name, the PHP to
  run and the subtasks it depends on.
- **Dependencies.** A subtask only runs when the subtasks it depends on are
  done.
- **Retries.** A failing subtask is retried up to `$maxRetries` times, and the
  error of the last attempt is stored.
- **Locking.** `lock()` marks a task as running, so two runners do not work on
  the same task. A stale lock is detected and released.
- **Transactions.** `beginTaskTransaction()` and `commitTaskTransaction()` wrap
  the changes of a subtask, so a failed run does not leave half written state.
- **A runner for the cli and for http.** `TaskRunner::start()` runs from the
  command line; `watch()` and `run()` are called over http, which is what a
  cron job or a webhook does.
- **Progress.** Every subtask reports its status, so a caller can show how far
  a job has come.
- **A hundred subtasks at a time.** `$numberOfSubtasks` is the batch size the
  runner works with.

## Requirements

- **PHP >= 8.3** with the `mbstring` extension
- [depage/db](https://github.com/depage/depage-db)
- a MySQL/MariaDB server

## Installation

```sh
composer require depage/tasks
```

## Usage

Create a task and add the work:

```php
use Depage\Db\Pdo;
use Depage\Tasks\Task;

$pdo = new Pdo('mysql:host=localhost;dbname=depage', 'user', 'password', ['prefix' => 'dp_']);

$task = Task::loadOrCreate($pdo, 'rebuild-search-index');

$task->addSubtask(
    'index the pages',
    'reindex(%1$s)',
    ['pages'],
);

$task->addSubtasks([
    ['name' => 'first', 'php' => 'step(1)'],
    ['name' => 'second', 'php' => 'step(2)', 'dependsOn' => 0],
]);
```

The second argument of `addSubtask()` is a `vsprintf()` format, so the params
are substituted into the PHP that is stored. `dependsOn` names another subtask
of the same task by index.

Run it:

```php
use Depage\Tasks\TaskRunner;

$runner = new TaskRunner($pdo);
$runner->start();          // from the cli
$runner->watch();          // over http, keeps going
$runner->run($task->taskId);
```

Follow the progress:

```php
$task = Task::load($pdo, $taskId);

echo $task->status;
echo $task->getNextSubtask();
```

A task and its subtasks are removed together:

```php
$task->remove();
```

The tables are created by `Task::updateSchema()`:

```php
Task::updateSchema($pdo);
```

## Development

```sh
make test       # run the PHPUnit test suite (needs a MySQL/MariaDB server)
make cs         # check the code style
make compat     # check the PHP version compatibility
make doc        # generate the API documentation
```

## License (dual)

- GPL-2.0: <https://www.gnu.org/licenses/gpl-2.0.html>
- MIT: <https://opensource.org/licenses/MIT>