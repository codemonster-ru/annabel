<?php

namespace Codemonster\Cms\Modules\Core;

enum ModuleProfile
{
    case Runtime;
    case Setup;
    case Recovery;
    case Management;
    case Maintenance;
}
