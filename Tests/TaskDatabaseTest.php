<?php

use PHPUnit\Framework\TestCase;

/**
 * Tests for the parts of the task class that talk to the database.
 *
 * TaskTest.php covers escapeParam(), which is the only part that does not
 * need a database. Everything here needs one and skips itself when none is
 * reachable, so that the suite still runs on a machine without mysql.
 *
 * Each test creates its own task and removes it afterwards, so the tests do
 * not depend on each other and leave nothing behind.
 **/
class TaskDatabaseTest extends TestCase
{
    protected ?\Depage\Db\Pdo $pdo = null;

    /**
     * tasks created by the running test, removed in tearDown()
     *
     * @var array<\Depage\Tasks\Task>
     **/
    protected array $tasks = [];

    // {{{ setUp()
    protected function setUp(): void
    {
        $this->pdo = depage_test_pdo('tasks_test_');

        if ($this->pdo === null) {
            depage_test_require_database();
            $this->markTestSkipped('no test database available');
        }

        \Depage\Tasks\Task::updateSchema($this->pdo);
    }
    // }}}
    // {{{ tearDown()
    protected function tearDown(): void
    {
        foreach ($this->tasks as $task) {
            try {
                $task->remove();
            } catch (\Throwable $e) {
                // a task that is already gone must not fail the teardown
            }
        }

        $this->tasks = [];
    }
    // }}}
    // {{{ createTask()
    /**
     * creates a task and registers it for removal
     *
     * @param string $name
     * @return \Depage\Tasks\Task
     **/
    protected function createTask(string $name = 'test task'): \Depage\Tasks\Task
    {
        $task = \Depage\Tasks\Task::create($this->pdo, $name, 'testproject');

        $this->tasks[] = $task;

        return $task;
    }
    // }}}

    // {{{ testUpdateSchema()
    public function testUpdateSchema()
    {
        // updateSchema() is idempotent: running it twice must not fail, since
        // it runs on every deploy
        \Depage\Tasks\Task::updateSchema($this->pdo);
        \Depage\Tasks\Task::updateSchema($this->pdo);

        $this->addToAssertionCount(1);
    }
    // }}}
    // {{{ testSchemaHasTheMigratedColumns()
    public function testSchemaHasTheMigratedColumns()
    {
        // the 2.5.0 migration renamed time_added/time_started/projectname and
        // added timeScheduled. The class writes the new names, so the schema
        // must have them.
        $query = $this->pdo->prepare(
            "SELECT COLUMN_NAME AS columnName
            FROM information_schema.columns
            WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = :table
                AND COLUMN_NAME IN ('timeAdded', 'timeStarted', 'projectName', 'timeScheduled')"
        );
        $query->execute(['table' => $this->pdo->prefix . '_tasks']);

        $columns = [];

        while ($row = $query->fetchObject()) {
            $columns[] = $row->columnName;
        }

        sort($columns);

        $this->assertSame(
            ['projectName', 'timeAdded', 'timeScheduled', 'timeStarted'],
            $columns,
            'the tasks table does not have the columns the 2.5.0 migration creates'
        );
    }
    // }}}
    // {{{ testSchemaHasNoPreMigrationColumns()
    public function testSchemaHasNoPreMigrationColumns()
    {
        // the migration renames rather than adds, so the old names must be
        // gone once it has run. COLUMN_NAME comparisons are case insensitive
        // in mysql, so the result is compared in php to tell "projectName"
        // from the pre migration "projectname".
        $query = $this->pdo->prepare(
            "SELECT COLUMN_NAME
            FROM information_schema.columns
            WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = :table"
        );
        $query->execute(['table' => $this->pdo->prefix . '_tasks']);

        $columns = [];

        while ($row = $query->fetchObject()) {
            $columns[] = $row->COLUMN_NAME;
        }

        $old = ['time_added', 'time_started', 'projectname'];

        $this->assertSame(
            [],
            array_values(array_intersect($columns, $old)),
            'the old column names are still present'
        );
    }
    // }}}
    // {{{ testCreateAndLoad()
    public function testCreateAndLoad()
    {
        $task = $this->createTask('create and load');

        $this->assertNotEmpty($task->taskId);

        $loaded = \Depage\Tasks\Task::load($this->pdo, $task->taskId);

        $this->assertNotFalse($loaded, 'a created task could not be loaded again');
        $this->assertEquals($task->taskId, $loaded->taskId);
    }
    // }}}
    // {{{ testLoadUnknownTask()
    public function testLoadUnknownTask()
    {
        $this->assertFalse(\Depage\Tasks\Task::load($this->pdo, 999999));
    }
    // }}}
    // {{{ testLoadByName()
    public function testLoadByName()
    {
        $name = 'load by name ' . uniqid();
        $task = $this->createTask($name);

        $tasks = \Depage\Tasks\Task::loadByName($this->pdo, $name);

        $this->assertIsArray($tasks);
        $this->assertCount(1, $tasks);
        $this->assertEquals($task->taskId, $tasks[0]->taskId);
    }
    // }}}
    // {{{ testLoadByNameUnknown()
    public function testLoadByNameUnknown()
    {
        $this->assertFalse(\Depage\Tasks\Task::loadByName($this->pdo, 'there is no task with this name'));
    }
    // }}}
    // {{{ testLoadOrCreate()
    public function testLoadOrCreate()
    {
        $name = 'load or create ' . uniqid();

        $first = \Depage\Tasks\Task::loadOrCreate($this->pdo, $name, 'testproject');
        $this->tasks[] = $first;

        $second = \Depage\Tasks\Task::loadOrCreate($this->pdo, $name, 'testproject');

        // the second call must reuse the task instead of adding another one
        $this->assertEquals($first->taskId, $second->taskId);

        $tasks = \Depage\Tasks\Task::loadByName($this->pdo, $name);
        $this->assertCount(1, $tasks);
    }
    // }}}
    // {{{ testAddSubtask()
    public function testAddSubtask()
    {
        $task = $this->createTask('add subtask');

        $id = $task->addSubtask('a subtask', 'return %s;', ['ok']);

        $this->assertNotEmpty($id);

        $progress = $task->getProgress();

        $this->assertEquals(0, $progress->percent, 'a task with one open subtask is not finished');
    }
    // }}}
    // {{{ testAddSubtaskEscapesParameters()
    public function testAddSubtaskEscapesParameters()
    {
        $task = $this->createTask('escape parameters');

        // the parameter is embedded into php code, so a quote must not break
        // out of the string
        $id = $task->addSubtask('quoted', 'return %s;', ["it's"]);

        $this->assertNotEmpty($id);
    }
    // }}}
    // {{{ testAddSubtasks()
    /**
     * @brief testAddSubtasks
     *
     * addSubtasks() takes an array of subtasks. "dependsOn" names another
     * subtask of the same array by index, and a subtask without it must not
     * raise a warning.
     *
     * @return  void
     */
    public function testAddSubtasks()
    {
        $task = $this->createTask('add subtasks');

        $task->addSubtasks([
            ['name' => 'first', 'php' => 'return 1;'],
            ['name' => 'second', 'php' => 'return 2;', 'dependsOn' => 0],
        ]);

        $progress = $task->getProgress();

        $this->assertEquals(0, $progress->percent, 'two open subtasks');
    }
    // }}}
    // {{{ testAddSubtasksWithoutDependsOn()
    /**
     * @brief testAddSubtasksWithoutDependsOn
     *
     * "dependsOn" is optional. addSubtasks() read it unguarded, which raised
     * "Undefined array key" for every subtask that left it out.
     *
     * @return  void
     */
    public function testAddSubtasksWithoutDependsOn()
    {
        $task = $this->createTask('add subtasks without dependsOn');

        $warnings = [];
        set_error_handler(function ($no, $str) use (&$warnings) {
            $warnings[] = $str;

            return true;
        });

        try {
            $task->addSubtasks([
                ['name' => 'first', 'php' => 'return 1;'],
                ['name' => 'second', 'php' => 'return 2;'],
            ]);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings, 'a subtask without dependsOn must not warn');

        $this->assertEquals(0, $task->getProgress()->percent);
    }
    // }}}
    // {{{ testGetProgress()
    public function testGetProgress()
    {
        $task = $this->createTask('progress');

        $task->addSubtask('one', 'return 1;');
        $task->addSubtask('two', 'return 2;');
        $task->addSubtask('three', 'return 3;');

        $this->assertEquals(0, $task->getProgress()->percent);

        // mark them done through the database, runSubtask() would execute the
        // php and the tests must not run arbitrary code
        $query = $this->pdo->prepare(
            "UPDATE {$this->pdo->prefix}_subtasks SET status = 'done' WHERE taskId = :taskId"
        );
        $query->execute(['taskId' => $task->taskId]);

        $this->assertEquals(100, $task->getProgress()->percent);
    }
    // }}}
    // {{{ testSetTaskStatus()
    public function testSetTaskStatus()
    {
        $task = $this->createTask('status');

        $task->setTaskStatus('generating');

        $loaded = \Depage\Tasks\Task::load($this->pdo, $task->taskId);

        $this->assertEquals('generating', $loaded->status);

        $task->setTaskStatus('done');

        $loaded = \Depage\Tasks\Task::load($this->pdo, $task->taskId);

        $this->assertEquals('done', $loaded->status);
    }
    // }}}
    // {{{ testRemove()
    public function testRemove()
    {
        $task = $this->createTask('remove me');
        $taskId = $task->taskId;

        $task->addSubtask('a subtask', 'return 1;');

        $task->remove();

        // the task and its subtasks must be gone
        $this->assertFalse(\Depage\Tasks\Task::load($this->pdo, $taskId));

        // tearDown() removes it again, which must not fail
        $this->addToAssertionCount(1);
    }
    // }}}
    // {{{ testNumberOfSubtasksIsUnchanged()
    public function testNumberOfSubtasksIsUnchanged()
    {
        // $numberOfSubtasks caps how many subtasks getNextSubtask() loads at
        // once. It is deliberately 100 and the task runner depends on it.
        //
        // The constructor is private and the property protected, so the
        // default is read off the class rather than an instance.
        // ReflectionProperty::setAccessible() would work too, but it is
        // deprecated since php 8.5.
        $default = (new ReflectionClass(\Depage\Tasks\Task::class))
            ->getDefaultProperties()['numberOfSubtasks'];

        $this->assertSame(100, $default);
    }
    // }}}
}

/* vim:set ft=php sw=4 sts=4 fdm=marker et : */
