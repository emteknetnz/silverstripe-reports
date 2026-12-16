<?php

namespace SilverStripe\Reports\Tests\Api\ReportHandlerTest;

use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Dev\TestOnly;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Reports\Report;
use SilverStripe\Versioned\Versioned;

class StageReport extends Report implements TestOnly
{
    public function title()
    {
        return 'Stage report';
    }

    public function columns()
    {
        return ['Title' => ['title' => 'Page title']];
    }

    public function parameterFields()
    {
        return FieldList::create([
            DropdownField::create('Stage', 'Stage', ['' => 'Current', 'Live' => 'Live']),
        ]);
    }

    public function sourceRecords($params, $sort, $limit)
    {
        $list = ($params['Stage'] ?? '') === 'Live'
            ? Versioned::get_by_stage(SiteTree::class, Versioned::LIVE)
            : SiteTree::get();
        return $list->filter('Title', ['Staged draft', 'Staged live'])->sort('Title');
    }
}
