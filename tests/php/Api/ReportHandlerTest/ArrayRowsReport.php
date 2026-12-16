<?php

namespace SilverStripe\Reports\Tests\Api\ReportHandlerTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Reports\Report;

class ArrayRowsReport extends Report implements TestOnly
{
    public function title()
    {
        return 'Array rows report';
    }

    public function columns()
    {
        return [
            'Label' => ['title' => 'Label'],
            'Count' => ['title' => 'Count'],
        ];
    }

    public function sourceRecords($params, $sort, $limit)
    {
        return ArrayList::create([
            ArrayData::create(['Label' => 'One', 'Count' => 1]),
            ArrayData::create(['Label' => 'Two', 'Count' => 2]),
        ]);
    }
}
