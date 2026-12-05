<?php

/**
 * @file    framework/task/task_runner.php
 *
 * depage cms task runner module
 *
 *
 * copyright (c) 2011-2014 Frank Hellenkamp [jonas@depage.net]
 * copyright (c) 2011 Lion Vollnhals [lion.vollnhals@googlemail.com]
 *
 * @author    Frank Hellenkamp [jonas@depage.net]
 * @author    Lion Vollnhals [lion.vollnhals@googlemail.com]
 */

namespace Depage\Tasks;

/*
 * task runner design:
 *
 * task_runner#task reads task with respective id from table *_tasks .
 * task is locked by writing a file lock.
 * individual subtasks are read from table *_subtasks .
 * each subtask and task has a status that is updated after running it.
 * if a subtask fails then its status is set to "failed: {$error_message}",
 * the corresponding task is also set to "failed".
 *
 * general errors are signaled by throwing exceptions. for example when
 * there is no such task or when the task is already running.
 *
 * logging is done to logs/depage_task_task_runner.log .
 *
 * php's max execution timeout is anticipated, the script is automatically
 * restarted and the task will be resumed.
 * dependent subtasks will also be redone.
 * if possible the script will be re-executed by php CLI, otherwise the
 * current request will be repeated.
 */

/*
 * @todo
 * webserver timeouts may happen before php max execution timeout:
 + "Your web server can have other timeout configurations that
 + may also interrupt PHP execution. Apache has a Timeout directive
 + and IIS has a CGI timeout function. Both default to 300 seconds.
 + See your web server documentation for specific details."
 +
 * @todo:
 *  - how to handle errors?
 *  - restart failed task!? wird erstmal nicht gebraucht!
 *  - what happens when a subtask takes longer than a specific timeout
*/

class TaskRunner
{
    // {{{ variables
    /**
     * @brief pdo instance of database connection
     **/
    protected $pdo = null;

    /**
     * @brief selfPath path to this script
     **/
    protected $selfPath = null;

    /**
     * @brief whether to use lowPriority for subtasks
     **/
    protected $lowPriority = true;

    /**
     * @brief baseUrl
     **/
    public $baseUrl = "";

    /**
     * @brief basePath
     **/
    public $basePath = "";

    protected $task = null;
    protected $abnormal_exit = false;
    // }}}

    // {{{ constructor
    public function __construct(\Depage\Db\Pdo $pdo)
    {
        $this->pdo = $pdo;
        $this->selfPath = realpath($_SERVER['SCRIPT_NAME']);

    }
    // }}}

    // {{{ start()
    /**
     * @brief start
     *
     * @param mixed
     * @return void
     **/
    public function start()
    {
        // run task if called from cli
        if (php_sapi_name() == 'cli') {
            // getopt() stops at a literal "--" separator in argv and reads the
            // command line at startup, so the options are parsed manually here
            $opt = $this->parseArgv();
            $this->baseUrl = $opt['conf-url'] ?? "";
            $this->basePath = isset($opt['dp-path']) ? realpath($opt['dp-path']) : false;

            if (isset($opt['watch'])) {
                echo("watching for new tasks\n");
                $this->watch();
            } elseif (isset($opt['task-id'])) {
                $this->runNow($opt['task-id'], true);
            } else {
                $this->help();
            }
        } else {
            $this->baseUrl = \DEPAGE_BASE;
            $this->basePath = \DEPAGE_PATH;

            // @todo implement
        }
    }
    // }}}
    // {{{ parseArgv()
    /**
     * @brief parseArgv
     *
     * parses the cli options of the given argv, tolerating a leading
     * "--" separator. both "--opt value" and "--opt=value" are supported.
     *
     * @param array $argv argv to parse, defaults to $_SERVER['argv']
     * @return array named options
     **/
    protected function parseArgv($argv = null)
    {
        $argv = $argv ?: $_SERVER['argv'];
        array_shift($argv);

        // getopt-style "--" separator
        $separator = array_search("--", $argv);
        if ($separator !== false) {
            array_splice($argv, $separator, 1);
        }

        $named = [];
        for ($i = 0, $j = count($argv); $i < $j; $i++) {
            $arg = $argv[$i];

            if (substr($arg, 0, 2) == '--') {
                $pos = strpos($arg, '=');
                if ($pos !== false) {
                    $named[substr($arg, 2, $pos - 2)] = substr($arg, $pos + 1);
                } else {
                    $k = substr($arg, 2);

                    if ($i + 1 < $j && $argv[$i + 1][0] !== '-') {
                        $named[$k] = $argv[$i + 1];
                        $i++;
                    } else {
                        $named[$k] = true;
                    }
                }
            } else if (substr($arg, 0, 1) == '-') {
                foreach (str_split(substr($arg, 1)) as $k) {
                    $named[$k] = true;
                }
            }
        }

        return $named;
    }
    // }}}
    // {{{ help()
    /**
     * @brief help
     *
     * prints the cli help for the task runner
     *
     * @return void
     **/
    protected function help()
    {
        echo("Usage: " . ($_SERVER['argv'][0] ?? "TaskRunner.php") . " <option>\n");
        echo("\n");
        echo("PARAMETERS:\n");
        echo("--watch            watch for new tasks and start them in the background\n");
        echo("--task-id <id>     run the task with the given id\n");
        echo("--dp-path <path>   path to the root directory of the current depage installation\n");
        echo("--conf-url <url>   url which is used to select current configuration\n");
        echo("-h, --help         show this help\n");
    }
    // }}}
    // {{{ runNow
    public function runNow($taskId, $lowPriority = true)
    {
        $this->lowPriority = $lowPriority;
        $this->task = Task::load($this->pdo, (int) $taskId);
        $this->abnormal_exit = true;
        register_shutdown_function([$this, "_atShutdown"]);

        if (!$this->task) {
            $this->log("task with id {$taskId} does not exist");
        } elseif ($this->task->status == "failed") {
            $this->log("task {$this->task->taskName} failed");
        } elseif ($this->task->lock()) {
            try {
                $this->log("starting task {$taskId} ({$this->task->taskName})");

                while ($subtask = $this->task->getNextSubtask()) {
                    // @todo change logging to log output of a task to one file per task
                    $subtask_name = "{$subtask->id} ({$subtask->name})";
                    $this->log("    starting subtask $subtask_name");

                    $status = $this->task->runSubtask($subtask);
                    if ($status === false) {
                        throw new \Exception("Parse Error or subtask returned false");
                    }

                    $this->log("    finished subtask $subtask_name");
                    $this->task->setSubtaskStatus($subtask, "done");
                }

                $this->log("finished task {$taskId} ({$this->task->taskName})");
                $this->task->setTaskStatus("done");
                $this->task->remove();

                $this->sendNotification("Task finished", "'{$this->task->taskName}' has finished successfully");
            } catch (\Exception $e) {
                // retry first, only fail the task once the subtask ran out of retries
                if ($this->task->retrySubtask($subtask)) {
                    $this->log("RETRYING AFTER ERROR: " . $e->getMessage());
                } else {
                    $this->task->setSubtaskError($subtask, $e->getMessage());
                    $this->task->setTaskStatus("failed");
                    $this->log("ERROR: " . $e->getMessage());

                    $this->sendNotification("Task failed", "'{$this->task->taskName}' failed with " . $e->getMessage());
                }
            }

            $this->task->unlock();
        } else {
            $this->log("task {$this->task->taskName} is already running");
        }

        $this->abnormal_exit = false;
    }
    // }}}
    // {{{ run
    public function run($taskId, $lowPriority = true)
    {
        $this->lowPriority = $lowPriority;
        $this->task = Task::load($this->pdo, (int) $taskId);

        if ($this->task->status != "failed" && $this->task->lock()) {
            $this->task->begin();
            $this->abnormal_exit = true;

            register_shutdown_function([$this, "_atShutdown"]);
        }
    }
    // }}}
    // {{{ watch()
    /**
     * @brief watches for tasks and runs them in a new process
     *
     * @return void
     **/
    public function watch()
    {
        while (true) {
            $tasks = Task::loadAll($this->pdo);

            // @todo handle notifications with mail delivery

            // @todo add a maximum number of concurrently running tasks
            foreach ($tasks as $task) {
                if ($task->status === null) {
                    $args = [
                        "dp-path" => $this->basePath,
                        "conf-url" => $this->baseUrl,
                        "task-id" => $task->taskId,
                    ];

                    if (!$task->isRunning()) {
                        echo($task->taskName . "\n");
                        $this->executeInBackground($this->basePath, $this->selfPath, $args, $this->lowPriority);
                    }
                }
            }
            sleep(1);
        }
    }
    // }}}
    // {{{ log()
    /**
     * @brief log
     *
     * @param mixed $message
     * @return void
     **/
    protected function log($message)
    {
        if (php_sapi_name() == 'cli') {
            error_log($message);
            //echo($message . "\n");
        } else {
            echo($message . "<br>\n");
        }
    }
    // }}}
    // {{{ sendNotification()
    /**
     * @brief sendNotification
     *
     * notifies the users about a task. Which users get notified is decided
     * by canNotifyUser(), so an application can restrict the notification
     * to the users that are allowed to act on the task without this class
     * knowing anything about projects or permissions.
     *
     * @param mixed $
     * @return void
     **/
    protected function sendNotification($title, $message)
    {
        if (class_exists("Depage\\Notifications\\Notification")) {
            $activeUsers = \Depage\Auth\User::loadActive($this->pdo);
            $tag = "depage.task";
            if ($this->task->projectName) {
                $tag .= ".project." . $this->task->projectName;
            }
            foreach ($activeUsers as $user) {
                if (!$this->canNotifyUser($user)) {
                    continue;
                }

                $newN = new \Depage\Notifications\Notification($this->pdo);
                $newN->setData([
                    'sid' => $user->sid,
                    'tag' => $tag,
                    'title' => $title,
                    'message' => $message,
                ])->save();
            }
        }
    }
    // }}}
    // {{{ canNotifyUser()
    /**
     * @brief canNotifyUser
     *
     * whether the given user should be notified about the running task. The
     * default notifies every active user; applications override this to
     * restrict the notification, for example to the users that may edit the
     * project the task belongs to.
     *
     * @param \Depage\Auth\User $user user to check
     * @return bool
     **/
    protected function canNotifyUser($user): bool
    {
        return true;
    }
    // }}}

    // {{{ _atShutdown
    public function _atShutdown()
    {
        if ($this->abnormal_exit) {
            // release last held lock, so that new task can grab it
            $this->task->unlock();

            $args = [
                "dp-path" => $this->basePath,
                "conf-url" => $this->baseUrl,
                "task-id" => $this->task->taskId,
            ];

            if (!$this->task->isRunning()) {
                $this->executeInBackground($this->basePath, $this->selfPath, $args, $this->lowPriority);
            }
        }
    }
    // }}}

    // private
    // {{{ executeInBackground()
    /**
    * executes another php script in background
    *
    * script is executed as background task
    * and function returns immediately to current script.
    *
    * @public
    *
    * @param    $path (string)
    * @param    $script (string)
    * @param    $args (string)
    * @param    $start_low_priority (bool)
    */
    private function executeInBackground($path, $script, $args = [], $start_low_priority = false)
    {
        $path_phpcli = $this->getPhpExecutable();

        if ($path_phpcli && is_executable($path_phpcli)) {
            $param = "";
            foreach ($args as $key => $value) {
                $param .= " --$key " . escapeshellarg($value);
            }

            // call script in background through cli executable
            // this is the finest, because cli scripts has generally no timeout
            // but unfortunately not available in all cases/platforms
            if (file_exists($script) || $path == '') {
                $script = escapeshellarg($script);

                $oldPath = getcwd();
                chdir($path);
                $prio_param = "";
                if (substr(php_uname(), 0, 7) == 'Windows') {
                    if ($start_low_priority) {
                        $prio_param = "/belownormal";
                    }
                    $fp = popen("start \"php subTask\" /min $prio_param \"" . str_replace("/", "\\", $path_phpcli) . "\" -f $script $args", "r");
                    usleep(500);
                    pclose($fp);
                } else {
                    if ($start_low_priority) {
                        $prio_param = "nice -n 19";
                    }
                    //echo("$prio_param \"$path_phpcli\" -f $script -- $param > /dev/null &");
                    $fp = popen("$prio_param \"$path_phpcli\" -f $script -- $param > /dev/null &", "r");
                    usleep(500);
                    pclose($fp);
                }
                chdir($oldPath);
            }
            // should only be called if original request was not by cli
        } else {
            // call script through http
            $host = $_SERVER['HTTP_HOST'];
            if ($host == "") {
                $host = $_SERVER['SERVER_NAME'];
            }
            if ($host == "") {
                $host = $_SERVER['SERVER_ADDR'];
            }
            if ($host == "") {
                $host = "localhost";
            }
            //$url = "http://{$host}{$conf->path_base}framework/{$script}?arg=" . urlencode($args);
            // TODO: fix url to adjust according to handlers
            $url = "http://{$host}{$_SERVER['REQUEST_URI']}";

            if (is_callable('curl_init')) {
                // call script through curl-interface
                $fp = curl_init($url);

                curl_setopt($fp, CURLOPT_HEADER, false);
                // hack for "non-blocking" -> has always a timout of 1 second
                curl_setopt($fp, CURLOPT_TIMEOUT, 1);
                curl_setopt($fp, CURLOPT_RETURNTRANSFER, true);

                curl_exec($fp);
                // TODO: does not work:
            } elseif (is_callable('fsockopen')) {
                // call script though fsockopen-interface
                $urlinfo = parse_url($url);

                if (!isset($urlinfo['port'])) {
                    $urlinfo['port'] = $_SERVER['SERVER_PORT'];
                }
                if (!isset($urlinfo['port'])) {
                    $urlinfo['port'] = 80;
                }

                $header .= "GET {$urlinfo['path']}?{$urlinfo['query']} HTTP/1.0\r\n";
                $header .= "Content-Type: application/x-www-form-urlencoded\r\n";
                $header .= "Content-Length: 0\r\n\r\n";

                $fp = fsockopen($urlinfo['host'], $urlinfo['port'], $errno, $errstr, 30);
                if ($fp) {
                    fputs($fp, $header);
                    fclose($fp);
                } else {
                    $this->log("could not execute '$script' by '$url'\n$errorno - $errstr");
                }
                // TODO: probably cannot work at all:
            } else {
                // call script through fopen -> this is ugly because it's blocking until
                // called script is finished or parent script has timed out
                $fp = fopen($url, 'r');
                stream_set_blocking($fp, 0); // @todo test non-blocking

                if ($fp) {
                    fclose($fp);
                } else {
                    $this->log("could not execute '$script' by '$url'\n$errorno - $errstr");
                }
            }
        }
    }
    // }}}
    // {{{ getPhpExecutable()
    private function getPhpExecutable()
    {
        // only some shells set this variable
        if (isset($_SERVER["_"])) {
            $exe = $_SERVER["_"];
        }
        if (php_sapi_name() === 'cli') {
            $exe = \PHP_BINARY;
        }
        if (empty($exe) || strpos($exe, "php") === false) {
            $exe = $this->getPhpExecutableFromPath();
        }

        return $exe;
    }
    // }}}
    // {{{ getPhpExecutableFromPath()
    // see http://stackoverflow.com/questions/3889486/how-to-get-the-path-of-the-php-bin-from-php/3889630#3889630
    private function getPhpExecutableFromPath(): string|false
    {
        $paths = explode(PATH_SEPARATOR, getenv('PATH'));

        // make sure to call the same php version, even if there are multiple versions installed
        $versionTests = [
            // debian based linux distributions
            "php" . PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION,

            // macports on mac os x / redhat, cent os, fedora
            "php" . PHP_MAJOR_VERSION . PHP_MINOR_VERSION,

            // some hosting providers
            "php" . PHP_MAJOR_VERSION,

            // fallback to just the default "php" executable, which may be the same version or not
            "php",
        ];
        foreach ($paths as $path) {
            foreach ($versionTests as $versionTest) {
                $php_executable = $path . DIRECTORY_SEPARATOR . $versionTest . (isset($_SERVER["WINDIR"]) ? ".exe" : "");
                if (file_exists($php_executable) && is_file($php_executable) && is_executable($php_executable)) {
                    return $php_executable;
                }
            }
        }
        return false; // not found
    }
    // }}}
}

/* vim:set ft=php sw=4 sts=4 fdm=marker : */
