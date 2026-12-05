<?php

use PHPUnit\Framework\TestCase;

/**
 * Tests for the task runner.
 *
 * The runner needs a database and a running task for most of its behaviour,
 * so these tests only cover the parts that can be reached without one.
 **/
class TaskRunnerTest extends TestCase
{
    // {{{ runner()
    /**
     * @brief runner
     *
     * builds a runner without touching the constructor, which reads
     * $_SERVER['SCRIPT_NAME']
     *
     * @return \Depage\Tasks\TaskRunner
     **/
    protected function runner()
    {
        $class = new ReflectionClass(\Depage\Tasks\TaskRunner::class);

        return $class->newInstanceWithoutConstructor();
    }
    // }}}
    // {{{ callCanNotifyUser()
    /**
     * @brief callCanNotifyUser
     *
     * canNotifyUser() is protected, so it is reached through reflection
     *
     * @param object $user
     * @return bool
     **/
    protected function callCanNotifyUser(object $runner, object $user): bool
    {
        $method = new ReflectionMethod($runner, 'canNotifyUser');

        return $method->invoke($runner, $user);
    }
    // }}}

    // {{{ testCanNotifyUserDefaultsToTrue()
    public function testCanNotifyUserDefaultsToTrue()
    {
        // the base implementation notifies every active user, so an
        // application that does not override it keeps the old behaviour
        $this->assertTrue($this->callCanNotifyUser($this->runner(), new stdClass()));
    }
    // }}}
    // {{{ testCanNotifyUserIsProtected()
    public function testCanNotifyUserIsProtected()
    {
        // the hook has to stay protected: it is an extension point for
        // subclasses, not part of the public api
        $method = new ReflectionMethod(\Depage\Tasks\TaskRunner::class, 'canNotifyUser');

        $this->assertTrue($method->isProtected());
    }
    // }}}
    // {{{ testCanNotifyUserCanBeOverridden()
    public function testCanNotifyUserCanBeOverridden()
    {
        // this is how an application restricts the notification to the users
        // that may act on the task, without the package knowing about
        // projects or permissions
        $runner = new class extends \Depage\Tasks\TaskRunner {
            public function __construct()
            {
                // the parent constructor reads $_SERVER['SCRIPT_NAME']
            }

            protected function canNotifyUser($user): bool
            {
                return $user->mayNotify ?? false;
            }
        };

        $allowed = new stdClass();
        $allowed->mayNotify = true;

        $denied = new stdClass();
        $denied->mayNotify = false;

        $this->assertTrue($this->callCanNotifyUser($runner, $allowed));
        $this->assertFalse($this->callCanNotifyUser($runner, $denied));
    }
    // }}}
    // {{{ testSendNotificationIsProtected()
    public function testSendNotificationIsProtected()
    {
        $method = new ReflectionMethod(\Depage\Tasks\TaskRunner::class, 'sendNotification');

        $this->assertTrue($method->isProtected());
    }
    // }}}
}

/* vim:set ft=php sw=4 sts=4 fdm=marker et : */
