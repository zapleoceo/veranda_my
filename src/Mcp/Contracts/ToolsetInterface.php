<?php

declare(strict_types=1);

namespace App\Mcp\Contracts;

use App\Mcp\Domain\Tool;

/** Инструменты одного раздела сайта. */
interface ToolsetInterface
{
    /** @return list<Tool> */
    public function tools(): array;
}
