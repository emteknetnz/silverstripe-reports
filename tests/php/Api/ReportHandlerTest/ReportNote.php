<?php

namespace SilverStripe\Reports\Tests\Api\ReportHandlerTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;

class ReportNote extends DataObject implements TestOnly
{
    private static string $table_name = 'ReportHandlerTest_ReportNote';

    private static array $db = [
        'Title' => 'Varchar',
        'Score' => 'Int',
        'Colour' => 'Varchar',
    ];
}
