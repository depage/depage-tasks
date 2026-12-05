<?php

use PHPUnit\Framework\TestCase;

/**
 * General tests for the task class.
 *
 * escapeParam() is the only part of the class that does not touch the
 * database, so it is the only one covered here. Everything else needs a
 * database and is left for a follow up.
 **/
class TaskTest extends TestCase
{
    // {{{ testEscapeParamString()
    public function testEscapeParamString()
    {
        $this->assertSame("'hello'", \Depage\Tasks\Task::escapeParam("hello"));
    }
    // }}}
    // {{{ testEscapeParamStringWithQuote()
    public function testEscapeParamStringWithQuote()
    {
        // the result is embedded into php code, so quotes must not escape it
        $escaped = \Depage\Tasks\Task::escapeParam("it's");

        $this->assertSame("it's", eval("return $escaped;"));
    }
    // }}}
    // {{{ testEscapeParamInt()
    public function testEscapeParamInt()
    {
        $this->assertSame("42", \Depage\Tasks\Task::escapeParam(42));
    }
    // }}}
    // {{{ testEscapeParamFloat()
    public function testEscapeParamFloat()
    {
        $this->assertSame("1.5", \Depage\Tasks\Task::escapeParam(1.5));
    }
    // }}}
    // {{{ testEscapeParamBool()
    public function testEscapeParamBool()
    {
        $this->assertSame("true", \Depage\Tasks\Task::escapeParam(true));
        $this->assertSame("false", \Depage\Tasks\Task::escapeParam(false));
    }
    // }}}
    // {{{ testEscapeParamNull()
    public function testEscapeParamNull()
    {
        $this->assertSame("NULL", \Depage\Tasks\Task::escapeParam(null));
    }
    // }}}
    // {{{ testEscapeParamArray()
    public function testEscapeParamArray()
    {
        $this->assertSame(
            "['a' => 1,'b' => 2]",
            \Depage\Tasks\Task::escapeParam(['a' => 1, 'b' => 2])
        );
    }
    // }}}
    // {{{ testEscapeParamEmptyArray()
    public function testEscapeParamEmptyArray()
    {
        $this->assertSame("[]", \Depage\Tasks\Task::escapeParam([]));
    }
    // }}}
    // {{{ testEscapeParamNestedArray()
    public function testEscapeParamNestedArray()
    {
        // nested keys are escaped explicitly, so a list keeps its indices
        $this->assertSame(
            "['a' => [0 => 1,1 => 2]]",
            \Depage\Tasks\Task::escapeParam(['a' => [1, 2]])
        );
    }
    // }}}
    // {{{ testEscapeParamArrayIsReevaluable()
    public function testEscapeParamArrayIsReevaluable()
    {
        $input = ['name' => 'value', 'nested' => [1, 2], 'flag' => true];

        $this->assertSame($input, eval("return " . \Depage\Tasks\Task::escapeParam($input) . ";"));
    }
    // }}}
    // {{{ testEscapeParamObject()
    public function testEscapeParamObject()
    {
        $input = new stdClass();
        $input->name = 'value';

        $result = eval("return " . \Depage\Tasks\Task::escapeParam($input) . ";");

        $this->assertInstanceOf(stdClass::class, $result);
        $this->assertSame('value', $result->name);
    }
    // }}}
    // {{{ testEscapeParamUnserializableObject()
    public function testEscapeParamUnserializableObject()
    {
        // __PHP_Incomplete_Class has no unserialize() counterpart, but the
        // parameter must still be emitted as valid php code
        $escaped = \Depage\Tasks\Task::escapeParam(new stdClass());

        $this->assertStringStartsWith("unserialize(", $escaped);
    }
    // }}}
}

/* vim:set ft=php sw=4 sts=4 fdm=marker et : */
