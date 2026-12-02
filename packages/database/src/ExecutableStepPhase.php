<?php

namespace Codemonster\Database;

enum ExecutableStepPhase: string
{
    case BeforeLoad = 'before_load';
    case BeforeExecute = 'before_execute';
    case AfterExecute = 'after_execute';
    case BeforeHistoryWrite = 'before_history_write';
}
