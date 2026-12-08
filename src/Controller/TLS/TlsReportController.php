<?php

declare(strict_types=1);

namespace App\Controller\TLS;

use App\DTO\Input\Common\Pagination;
use App\DTO\Input\DMARC\ReportBulkDelete;
use App\DTO\Output\Common\PaginationApi;
use App\DTO\Output\Common\PaginationMetaApi;
use App\DTO\Output\TLS\TlsReportApi;
use App\Entity\TLS\TlsReport;
use App\Helper\Export;
use App\Mapper\TLS\TlsReportEntityToApiMapper;
use App\Repository\TLS\TlsReportRepository;
use App\Service\TLS\TlsReportExporter;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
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
final class TlsReportController extends AbstractController
{
    public function __construct(
        private readonly MicroMapperInterface $microMapper,
        private readonly TlsReportRepository $repository,
        private readonly TlsReportExporter $exporter,
    ) {}

    #[OA\Get(
        summary: 'Gets a list of SMTP TLS reports.',
        security: [['Bearer' => []]],
    )]
    #[OA\Response(
        response: 200,
        description: 'Paginated list of TLS reports, without their policies.',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: new Model(type: TlsReportApi::class))),
                new OA\Property(property: 'meta', ref: new Model(type: PaginationMetaApi::class)),
            ],
            type: 'object'
        )
    )]
    #[OA\Tag(name: 'TLS')]
    #[Route('/v1/tls/reports', name: 'app_tls_reports_list', methods: [Request::METHOD_GET])]
    public function list(
        #[MapQueryString]
        Pagination $pagination,
    ): JsonResponse {
        $paginator = $this->repository->getReportsPaginated($pagination);

        return new JsonResponse(new PaginationApi(
            items: $this->microMapper->mapMultiple($paginator, TlsReportApi::class),
            meta: new PaginationMetaApi($paginator, TlsReport::class),
        ));
    }

    #[OA\Get(
        summary: 'Exports the SMTP TLS reports the filters select, as CSV or JSON.',
        description: 'Takes the same filters as the list of TLS reports. One row per policy, with its report\'s organization, ID, and date range. When the filters name a policy domain, only that domain\'s policies are written. Dates are in UTC. The page and page size are ignored.',
        security: [['Bearer' => []]],
    )]
    #[OA\Parameter(name: 'format', in: 'query', required: false, schema: new OA\Schema(type: 'string', default: 'csv', enum: ['csv', 'json']))]
    #[OA\Response(response: 200, description: 'The reports, as text/csv or application/json, sent as a download.')]
    #[OA\Response(response: 400, description: 'The format is neither csv nor json.')]
    #[OA\Tag(name: 'TLS')]
    #[Route('/v1/tls/reports/export', name: 'app_tls_reports_export', methods: [Request::METHOD_GET], priority: 1)]
    public function export(
        #[MapQueryString]
        Pagination $pagination = new Pagination(),
        #[MapQueryParameter]
        string $format = 'csv',
    ): Response {
        return Export::response($format, 'tls-reports', function ($stream, string $format) use ($pagination): void {
            'csv' === $format ? $this->exporter->writeCsv($pagination, $stream) : $this->exporter->writeJson($pagination, $stream);
        });
    }

    #[OA\Get(
        summary: 'Gets a single SMTP TLS report, with its policies and failure details.',
        security: [['Bearer' => []]],
    )]
    #[OA\Response(response: 200, description: 'A single TLS report.', content: new Model(type: TlsReportApi::class))]
    #[OA\Tag(name: 'TLS')]
    #[Route('/v1/tls/reports/{report}', name: 'app_tls_reports_get', methods: [Request::METHOD_GET])]
    public function get(TlsReport $report): JsonResponse
    {
        return new JsonResponse($this->microMapper->map($report, TlsReportApi::class, [
            TlsReportEntityToApiMapper::WITH_POLICIES => true,
        ]));
    }

    #[OA\Get(
        summary: 'Gets a single SMTP TLS report\'s JSON as it arrived.',
        security: [['Bearer' => []]],
    )]
    #[OA\Response(response: 200, description: 'The report\'s JSON.')]
    #[OA\Tag(name: 'TLS')]
    #[Route('/v1/tls/reports/{report}/json', name: 'app_tls_reports_get_json', methods: [Request::METHOD_GET])]
    public function rawJson(TlsReport $report): Response
    {
        return new Response($report->getRawJson(), 200, ['Content-Type' => 'application/json']);
    }

    #[OA\Delete(
        summary: 'Deletes a single SMTP TLS report.',
        security: [['Bearer' => []]],
    )]
    #[OA\Response(response: 200, description: 'Report deleted.')]
    #[OA\Tag(name: 'TLS')]
    #[Route('/v1/tls/reports/{report}', name: 'app_tls_reports_delete', methods: [Request::METHOD_DELETE])]
    public function delete(TlsReport $report): JsonResponse
    {
        $this->repository->deleteMany([$report]);

        return new JsonResponse();
    }

    #[OA\Delete(
        summary: 'Deletes selected SMTP TLS reports.',
        security: [['Bearer' => []]],
    )]
    #[OA\Response(response: 200, description: 'Bulk delete result.')]
    #[OA\Tag(name: 'TLS')]
    #[Route('/v1/tls/reports', name: 'app_tls_reports_delete_bulk', methods: [Request::METHOD_DELETE])]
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
