<?php

namespace SilverStripe\Reports\Tests\Api\ReportHandlerTest;

use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Dev\TestOnly;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\TreeDropdownField;
use SilverStripe\Reports\Report;

class NoteReport extends Report implements TestOnly
{
    public static bool $formatted = false;

    public function title()
    {
        return 'Notes report';
    }

    public function description()
    {
        return 'Lists the test notes';
    }

    public function columns()
    {
        return [
            'Title' => [
                'title' => 'Note title',
                'formatting' => function () {
                    NoteReport::$formatted = true;
                    return '<b>formatted</b>';
                },
            ],
            'Score' => ['title' => 'Score'],
            'Colour' => [],
        ];
    }

    public function parameterFields()
    {
        return FieldList::create([
            DropdownField::create('Colour', 'Colour of note', ['' => 'Any', 'red' => 'Red', 'blue' => 'Blue']),
            TreeDropdownField::create('ParentPage', 'Parent page', SiteTree::class),
        ]);
    }

    public function sourceRecords($params, $sort, $limit)
    {
        $filters = [];
        foreach (['Colour', 'Title'] as $name) {
            if (isset($params[$name]) && $params[$name] !== '') {
                $filters[$name] = $params[$name];
            }
        }
        return ReportNote::get()->filter($filters)->sort('Title');
    }
}
