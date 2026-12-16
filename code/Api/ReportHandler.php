<?php

declare(strict_types=1);

namespace SilverStripe\Reports\Api;

use SilverStripe\Admin\Api\ApiController;
use SilverStripe\Admin\Api\ApiException;
use SilverStripe\Admin\Api\RecordLister;
use SilverStripe\Admin\Api\ServedSchemaFactory;
use SilverStripe\Admin\Api\TitledResourceHandler;
use SilverStripe\Admin\Dev\Sabotage;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Model\List\SS_List;
use SilverStripe\ORM\DataObject;
use SilverStripe\Reports\Report;
use SilverStripe\Security\Security;
use SilverStripe\Versioned\Versioned;

/**
 * Serves reports, which are not DataObjects, so the served-class registry cannot hold them. A report is found by
 * comparing its name with the names of Report::get_reports(), and a class is never built from the name.
 */
class ReportHandler implements TitledResourceHandler
{
    use Injectable;

    public function getResourceTitle(): string
    {
        return _t(__CLASS__ . '.RESOURCE_TITLE', 'Reports');
    }

    public function handleApiRequest(HTTPRequest $request, string $rest, ApiController $controller): HTTPResponse
    {
        $method = $request->httpMethod();
        if ($method === 'GET' && $rest === '') {
            return $this->createJsonResponse($this->list());
        }
        if ($method === 'GET' && preg_match('#^([^/:]+)(/rows)?$#', $rest, $matches)) {
            $report = $this->resolveReport($matches[1], $controller);
            return $this->createJsonResponse(
                isset($matches[2]) ? $this->listRows($request, $report) : $this->read($report, $controller)
            );
        }
        if ($method === 'POST' && preg_match('#^([^/:]+):export$#', $rest, $matches)) {
            $report = $this->resolveReport($matches[1], $controller);
            return $this->createExportResponse($report, $matches[1], $controller->parseJsonBody($request, true));
        }
        throw $controller->createNotFound();
    }

    /**
     * @return array{items: array<int, array{name: string, title: string, description: string}>}
     */
    private function list(): array
    {
        $items = [];
        foreach (Report::get_reports() as $report) {
            if ($report->canView(Security::getCurrentUser())) {
                $items[] = [
                    'name' => $this->createName($report),
                    'title' => (string) $report->title(),
                    'description' => (string) $report->description(),
                ];
            }
        }
        if (!$items) {
            throw $this->createForbidden();
        }
        return ['items' => $items];
    }

    private function read(Report $report, ApiController $controller): array
    {
        $parameterFields = $this->readParameterFields($report);
        $filterSchema = null;
        if ($parameterFields && $parameterFields->count()) {
            $form = Form::create($controller, 'ReportFilter', $parameterFields, FieldList::create());
            $form->disableSecurityToken();
            $filterSchema = ServedSchemaFactory::singleton()->createFilterSchema($form);
        }
        return [
            'name' => $this->createName($report),
            'title' => (string) $report->title(),
            'description' => (string) $report->description(),
            'columns' => $this->createColumns($report),
            'filterSchema' => $filterSchema,
        ];
    }

    /**
     * @return array{items: array, total: int, limit: int, offset: int}
     */
    private function listRows(HTTPRequest $request, Report $report): array
    {
        [$limit, $offset] = RecordLister::singleton()->readPaging($request);
        $filters = $request->getVar('filters');
        $names = array_column($this->createColumns($report), 'name');
        $params = $this->createParams($report, is_array($filters) ? $filters : []);
        return $this->inDraftMode(function () use ($report, $params, $names, $limit, $offset) {
            $list = $this->readRows($report, $params);
            $items = [];
            foreach ($list->limit($limit, $offset) as $record) {
                $items[] = $this->createItem($record, $names);
            }
            return ['items' => $items, 'total' => $list->count(), 'limit' => $limit, 'offset' => $offset];
        });
    }

    private function createExportResponse(Report $report, string $name, array $body): HTTPResponse
    {
        $filters = $body['filters'] ?? [];
        if (!is_array($filters)) {
            throw new ApiException(
                422,
                'validation_failed',
                _t(__CLASS__ . '.INVALID_FILTERS', 'The filters must be an object.'),
                'filters'
            );
        }
        $columns = $this->createColumns($report);
        $names = array_column($columns, 'name');
        $params = $this->createParams($report, $filters);
        $rows = $this->inDraftMode(function () use ($report, $params, $names) {
            $rows = [];
            foreach ($this->readRows($report, $params) as $record) {
                $rows[] = array_map(
                    fn ($value) => is_bool($value) ? (int) $value : $value,
                    array_diff_key($this->createItem($record, $names), ['ID' => true])
                );
            }
            return $rows;
        });
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, array_column($columns, 'title'), ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($handle, $row, ',', '"', '');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);
        return HTTPResponse::create($csv, 200)
            ->addHeader('Content-Type', 'text/csv; charset=utf-8')
            ->addHeader('Content-Disposition', 'attachment; filename="' . $name . '.csv"')
            ->addHeader('Cache-Control', 'private');
    }

    private function createJsonResponse(array $data): HTTPResponse
    {
        return HTTPResponse::create(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 200)
            ->addHeader('Content-Type', 'application/json')
            ->addHeader('Cache-Control', 'private');
    }

    /**
     * The rows of the report. A report that groups its records, such as the site-wide content report, returns one
     * list for each group, and its rows are those lists one after another.
     *
     * @param array<string, string> $params
     */
    private function readRows(Report $report, array $params): SS_List
    {
        $records = $report->sourceRecords($params, null, null);
        if ($records instanceof SS_List) {
            return $records;
        }
        $rows = ArrayList::create();
        foreach ($records as $list) {
            $rows->merge($list);
        }
        return $rows;
    }

    /**
     * Runs the callback in the draft reading mode, as the old report admin did
     */
    private function inDraftMode(callable $callback): array
    {
        return Versioned::withVersionedMode(function () use ($callback) {
            Versioned::set_stage(Versioned::DRAFT);
            return $callback();
        });
    }

    private function resolveReport(string $name, ApiController $controller): Report
    {
        if (Sabotage::isOn('report-builds-any-class')) {
            $class = str_replace('-', '\\', $name);
            if (class_exists($class)) {
                return $class::create();
            }
        }
        foreach (Report::get_reports() as $report) {
            if ($this->createName($report) === $name) {
                if (!$report->canView(Security::getCurrentUser())) {
                    throw $this->createForbidden();
                }
                return $report;
            }
        }
        throw $controller->createNotFound();
    }

    private function createName(Report $report): string
    {
        return str_replace('\\', '-', $report::class);
    }

    private function createForbidden(): ApiException
    {
        return new ApiException(403, 'forbidden', _t(__CLASS__ . '.FORBIDDEN', 'You cannot view this report.'));
    }

    /**
     * @return array<int, array{name: string, title: string}>
     */
    private function createColumns(Report $report): array
    {
        $columns = [];
        foreach ($report->columns() as $name => $info) {
            $columns[] = ['name' => (string) $name, 'title' => (string) ($info['title'] ?? $name)];
        }
        return $columns;
    }

    /**
     * Keeps the filters that name a parameter field of the report and hold a single value
     *
     * @return array<string, string>
     */
    private function createParams(Report $report, array $filters): array
    {
        $parameterFields = $this->readParameterFields($report);
        $params = [];
        foreach ($parameterFields ? $parameterFields->dataFields() : [] as $field) {
            $name = $field->getName();
            if (isset($filters[$name]) && is_scalar($filters[$name])) {
                $params[$name] = (string) $filters[$name];
            }
        }
        return $params;
    }

    /**
     * parameterFields() is optional on a report, so Report has no such method.
     */
    private function readParameterFields(Report $report): ?FieldList
    {
        return $report->hasMethod('parameterFields') ? $report->parameterFields() : null;
    }

    /**
     * @param string[] $names The column names
     */
    private function createItem(object $record, array $names): array
    {
        $item = [];
        if ($record instanceof DataObject && $record->exists()) {
            $item['ID'] = $record->ID;
        }
        foreach ($names as $name) {
            $value = $record instanceof DataObject ? $record->relField($name) : $record->$name;
            if (is_object($value) && method_exists($value, 'getValue')) {
                $value = $value->getValue();
            }
            $item[$name] = is_scalar($value) ? $value : null;
        }
        return $item;
    }
}
