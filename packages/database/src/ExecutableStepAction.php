<?php

namespace Codemonster\Database;

enum ExecutableStepAction: string
{
    case Migrate = 'migrate';
    case Rollback = 'rollback';
    case Seed = 'seed';
}
