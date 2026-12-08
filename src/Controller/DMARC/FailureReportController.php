<?php

declare(strict_types=1);

namespace App\Controller\DMARC;

use App\DTO\Input\Common\Pagination;
use App\DTO\Input\DMARC\ReportBulkDelete;
use App\DTO\Output\Common\PaginationApi;
use App\DTO\Output\Common\PaginationMetaApi;
use App\DTO\Output\DMARC\FailureReportApi;
use App\Entity\DMARC\FailureReport;
use App\Helper\Export;
use App\Mapper\DMARC\FailureReportEntityToApiMapper;
use App\Repository\DMARC\FailureReportRepository;
use App\Service\DMARC\FailureReportExporter;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfonycasts\MicroMapper\MicroMapperInterface;

#[IsGranted('ROLE_USER')]
final class FailureReportController extends AbstractController
{
    public function __construct(
        private readonly MicroMapperInterface $microMapper,
        private readonly FailureReportRepository $repository,
        private readonly FailureReportExporter $exporter,
    ) {}

    #[OA\Get(
        summary: 'Gets a list of DMARC failure reports.',
        security: [['Bearer' => []]],
    )]
    #[OA\Response(
        response: 200,
        description: 'Paginated list of failure reports, without their fields and headers.',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: new Model(type: FailureReportApi::class))),
                new OA\Property(property: 'meta', ref: new Model(type: PaginationMetaApi::class)),
            ],
            type: 'object'
        )
    )]
    #[OA\Tag(name: 'DMARC')]
    #[Route('/v1/dmarc/failure-reports', name: 'app_failure_reports_list', methods: [Request::METHOD_GET])]
    public function list(
        #[MapQueryString]
        Pagination $pagination,
    ): JsonResponse {
        $paginator = $this->repository->getReportsPaginated($pagination);

        return new JsonResponse(new PaginationApi(
            items: $this->microMapper->mapMultiple($paginator, FailureReportApi::class),
            meta: new PaginationMetaApi($paginator, FailureReport::class),
        ));
    }

    #[OA\Get(
        summary: 'Exports the DMARC failure reports the filters select, as CSV or JSON.',
        description: 'Takes the same filters as the list of failure reports. One row per report, without the headers and body of the message that failed. Dates are in UTC. The page and page size are ignored.',
        security: [['Bearer' => []]],
    )]
    #[OA\Parameter(name: 'format', in: 'query', required: false, schema: new OA\Schema(type: 'string', default: 'csv', enum: ['csv', 'json']))]
    #[OA\Response(response: 200, description: 'The reports, as text/csv or application/json, sent as a download.')]
    #[OA\Response(response: 400, description: 'The format is neither csv nor json.')]
    #[OA\Tag(name: 'DMARC')]
    #[Route('/v1/dmarc/failure-reports/export', name: 'app_failure_reports_export', methods: [Request::METHOD_GET], priority: 1)]
    public function export(
        #[MapQueryString]
        Pagination $pagination = new Pagination(),
        #[MapQueryParameter]
        string $format = 'csv',
    ): Response {
        return Export::response($format, 'failure-reports', function ($stream, string $format) use ($pagination): void {
            'csv' === $format ? $this->exporter->writeCsv($pagination, $stream) : $this->exporter->writeJson($pagination, $stream);
        });
    }

    #[OA\Get(
        summary: 'Gets a single DMARC failure report, with every field and the headers of the message that failed.',
        security: [['Bearer' => []]],
    )]
    #[OA\Response(response: 200, description: 'A single failure report.', content: new Model(type: FailureReportApi::class))]
    #[OA\Tag(name: 'DMARC')]
    #[Route('/v1/dmarc/failure-reports/{report}', name: 'app_failure_reports_get', methods: [Request::METHOD_GET])]
    public function get(FailureReport $report): JsonResponse
    {
        return new JsonResponse($this->microMapper->map($report, FailureReportApi::class, [
            FailureReportEntityToApiMapper::WITH_DETAILS => true,
        ]));
    }

    #[OA\Get(
        summary: 'Gets a single DMARC failure report email as it arrived, the message that failed included.',
        security: [['Bearer' => []]],
    )]
    #[OA\Response(response: 200, description: 'The report email, as message/rfc822.')]
    #[OA\Tag(name: 'DMARC')]
    #[Route('/v1/dmarc/failure-reports/{report}/raw', name: 'app_failure_reports_get_raw', methods: [Request::METHOD_GET])]
    public function raw(FailureReport $report): Response
    {
        // Downloaded, never shown: the message that failed may be HTML.
        return new Response($report->getRawMessage(), 200, [
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'failure-report.eml'),
            'Content-Type' => 'message/rfc822',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    #[OA\Delete(
        summary: 'Deletes a single DMARC failure report.',
        security: [['Bearer' => []]],
    )]
    #[OA\Response(response: 200, description: 'Report deleted.')]
    #[OA\Tag(name: 'DMARC')]
    #[Route('/v1/dmarc/failure-reports/{report}', name: 'app_failure_reports_delete', methods: [Request::METHOD_DELETE])]
    public function delete(FailureReport $report): JsonResponse
    {
        $this->repository->deleteMany([$report]);

        return new JsonResponse();
    }

    #[OA\Delete(
        summary: 'Deletes selected DMARC failure reports.',
        security: [['Bearer' => []]],
    )]
    #[OA\Response(response: 200, description: 'Bulk delete result.')]
    #[OA\Tag(name: 'DMARC')]
    #[Route('/v1/dmarc/failure-reports', name: 'app_failure_reports_delete_bulk', methods: [Request::METHOD_DELETE])]
    public function deleteBulk(
        #[MapRequestPayload]
        ReportBulkDelete $input,
    ): JsonResponse {
        $ids = array_values(array_unique($input->ids));
        $reports = $this->repository->getReportsByIds($ids);
        if (count($ids) !== count($reports)) {
            throw $this->createNotFoundException('Some of the reports do not exist.');
        }

        $this->repository->deleteMany($reports);

        return new JsonResponse(['deletedCount' => count($reports)]);
    }
}
