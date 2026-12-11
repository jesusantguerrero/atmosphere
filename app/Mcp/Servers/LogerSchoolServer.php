<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\ListSchoolEventsTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Loger School Agenda')]
#[Version('1.0.0')]
class LogerSchoolServer extends Server
{
    protected array $tools = [ListSchoolEventsTool::class];
}
