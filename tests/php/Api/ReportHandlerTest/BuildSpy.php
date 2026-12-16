<?php

namespace SilverStripe\Reports\Tests\Api\ReportHandlerTest;

class BuildSpy
{
    public static bool $built = false;

    public function __construct()
    {
        BuildSpy::$built = true;
    }
}
