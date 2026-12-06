<?php

namespace SilverStripe\Reports\Api;

use SilverStripe\Admin\Api\ApiController;
use SilverStripe\Admin\Api\ApiException;
use SilverStripe\Admin\Api\RecordLister;
use SilverStripe\Admin\Api\RecordResolver;
use SilverStripe\Admin\Api\ResourceHandler;
use SilverStripe\Admin\Api\ServedSchemaFactory;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\RequestHandler;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\ORM\DataList;
use SilverStripe\Reports\Report;
use SilverStripe\Security\Security;
use SilverStripe\Versioned\Versioned;

/**
 * Serves reports, which are not DataObjects, so the served-class registry cannot hold them.
 */
class ReportHandler implements ResourceHandler
{
    use Injectable;

    public function handleApiRequest(HTTPRequest $request, string $rest, ApiController $controller): HTTPResponse
    {
        $parts = $rest === '' ? [] : explode('/', $rest);
        $name = $parts[0] ?? '';
        $method = $request->httpMethod();
        if ($method === 'GET' && !$parts) {
            return $controller->jsonSuccess(200, $this->list())->addHeader('Cache-Control', 'private');
        }
        if ($method === 'GET' && count($parts) === 1) {
            return $controller->jsonSuccess(200, $this->read($name, $controller))
                ->addHeader('Cache-Control', 'private');
        }
        if ($method === 'GET' && count($parts) === 2 && $parts[1] === 'rows') {
            return $controller->jsonSuccess(200, $this->listRows($request, $name))
                ->addHeader('Cache-Control', 'private');
        }
        if ($method === 'POST' && count($parts) === 1) {
            return $this->createExportResponse($request, $name, $controller);
        }
        throw RecordResolver::singleton()->createNotFound();
    }

    public function list(): array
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

    public function read(string $name, RequestHandler $controller): array
    {
        $report = $this->resolveReport($name);
        $parameterFields = $this->readParameterFields($report);
        $filterSchema = null;
        if ($parameterFields && $parameterFields->count()) {
            $form = Form::create($controller, 'ReportFilter', $parameterFields, FieldList::create());
            $form->disableSecurityToken();
            $filterSchema = ServedSchemaFactory::singleton()
                ->createSchema($form, 'schema,state', 'reports/reports/' . $name);
        }
        return [
            'name' => $name,
            'title' => (string) $report->title(),
            'description' => (string) $report->description(),
            'columns' => $this->createColumns($report),
            'filterSchema' => $filterSchema,
        ];
    }

    public function listRows(HTTPRequest $request, string $name): array
    {
        $report = $this->resolveReport($name);
        [$limit, $offset] = RecordLister::singleton()->readPaging($request);
        $filters = $request->getVar('filters');
        if ($filters !== null && !is_array($filters)) {
            throw new ApiException(400, 'invalid_filter', 'The filters must be given as filters[Name]=value.');
        }
        $names = $this->createColumnNames($report);
        $params = $this->createParams($report, $filters ?? []);
        return Versioned::withVersionedMode(function () use ($report, $params, $names, $limit, $offset) {
            Versioned::set_stage(Versioned::DRAFT);
            $list = $this->readSourceRecords($report, $params);
            $total = $list->count();
            $items = [];
            foreach ($list->limit($limit, $offset) as $record) {
                $items[] = $this->createItem($record, $names);
            }
            return ['items' => $items, 'total' => $total, 'limit' => $limit, 'offset' => $offset];
        });
    }

    /**
     * @return array{string, string} The file name and the CSV text
     */
    public function createExport(array $body, string $name): array
    {
        $report = $this->resolveReport($name);
        $filters = $body['filters'] ?? [];
        if (!is_array($filters)) {
            throw new ApiException(422, 'validation_failed', 'The filters must be an object.', 'filters');
        }
        $names = $this->createColumnNames($report);
        $params = $this->createParams($report, $filters);
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, array_column($this->createColumns($report), 'title'), ',', '"', '');
        Versioned::withVersionedMode(function () use ($report, $params, $names, $handle) {
            Versioned::set_stage(Versioned::DRAFT);
            foreach ($this->readSourceRecords($report, $params) as $record) {
                $row = array_intersect_key($this->createItem($record, $names), array_flip($names));
                fputcsv($handle, array_map(fn ($value) => is_bool($value) ? (int) $value : $value, $row), ',', '"', '');
            }
        });
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);
        return [$name . '.csv', $csv];
    }

    /**
     * The one answer that is a file instead of JSON. The URL segment is <name>:export.
     */
    private function createExportResponse(
        HTTPRequest $request,
        string $segment,
        ApiController $controller
    ): HTTPResponse {
        [$name, $action] = array_pad(explode(':', $segment, 2), 2, '');
        if ($action !== 'export') {
            throw RecordResolver::singleton()->createNotFound();
        }
        [$fileName, $csv] = $this->createExport($controller->parseJsonBody($request, true), $name);
        return $controller->getResponse()
            ->addHeader('Content-Type', 'text/csv; charset=utf-8')
            ->addHeader('Content-Disposition', 'attachment; filename="' . $fileName . '"')
            ->addHeader('Cache-Control', 'private')
            ->setBody($csv);
    }

    private function resolveReport(string $name): Report
    {
        foreach (Report::get_reports() as $report) {
            if ($this->createName($report) === $name) {
                if (!$report->canView(Security::getCurrentUser())) {
                    throw $this->createForbidden();
                }
                return $report;
            }
        }
        throw new ApiException(404, 'not_found', 'The report does not exist.');
    }

    private function createName(Report $report): string
    {
        return str_replace('\\', '-', get_class($report));
    }

    private function createForbidden(): ApiException
    {
        return new ApiException(403, 'forbidden', 'You cannot view this report.');
    }

    /**
     * @return array<int, array{name: string, title: string}>
     */
    private function createColumns(Report $report): array
    {
        $columns = [];
        foreach ($report->columns() as $columnName => $info) {
            $columns[] = ['name' => (string) $columnName, 'title' => (string) ($info['title'] ?? $columnName)];
        }
        return $columns;
    }

    private function createColumnNames(Report $report): array
    {
        return array_column($this->createColumns($report), 'name');
    }

    /**
     * Keeps only the names of the report's parameter fields.
     */
    private function createParams(Report $report, array $filters): array
    {
        $parameterFields = $this->readParameterFields($report);
        $params = [];
        foreach ($parameterFields ? $parameterFields->dataFields() : [] as $field) {
            if (isset($filters[$field->getName()]) && is_scalar($filters[$field->getName()])) {
                $params[$field->getName()] = (string) $filters[$field->getName()];
            }
        }
        return $params;
    }

    /**
     * Subclasses differ in how many arguments sourceRecords() takes, and a surplus one is ignored.
     */
    private function readSourceRecords(Report $report, array $params): ArrayList|DataList
    {
        return $report->sourceRecords($params, null, null);
    }

    /**
     * parameterFields() is optional on a report, so Report has no such method.
     */
    private function readParameterFields(Report $report): ?FieldList
    {
        return $report->hasMethod('parameterFields') ? $report->parameterFields() : null;
    }

    private function createItem(object $record, array $names): array
    {
        $item = [];
        if (isset($record->ID)) {
            $item['ID'] = $record->ID;
        }
        foreach ($names as $columnName) {
            $value = match (true) {
                $record->hasMethod('relField') => $record->relField($columnName),
                $record->hasMethod($columnName) => $record->$columnName(),
                default => $record->$columnName,
            };
            if (is_object($value) && method_exists($value, 'getValue')) {
                $value = $value->getValue();
            }
            $item[$columnName] = is_scalar($value) ? $value : null;
        }
        return $item;
    }
}
