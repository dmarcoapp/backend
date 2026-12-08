<?php

declare(strict_types=1);

namespace App\Controller\DMARC;

use App\DTO\Input\Common\Pagination;
use App\Service\DMARC\RecordExporter;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class RecordExportController extends AbstractController
{
    public function __construct(
        private readonly RecordExporter $exporter,
    ) {}

    #[OA\Get(
        summary: 'Exports the records of the reports the filters select, as CSV or JSON.',
        description: 'Takes the same filters as the list of reports. One row per record, with its report\'s organization, ID, domain, and date range. Dates are in UTC. The page and page size are ignored: every matching report is exported.',
        security: [['Bearer' => []]],
    )]
    #[OA\Parameter(name: 'format', in: 'query', required: false, schema: new OA\Schema(type: 'string', default: 'csv', enum: ['csv', 'json']))]
    #[OA\Response(response: 200, description: 'The records, as text/csv or application/json, sent as a download.')]
    #[OA\Response(response: 400, description: 'The format is neither csv nor json.')]
    #[OA\Tag(name: 'DMARC')]
    #[Route('/v1/dmarc/records/export', name: 'app_records_export', methods: [Request::METHOD_GET])]
    public function export(
        #[MapQueryString]
        Pagination $pagination = new Pagination(),
        #[MapQueryParameter]
        string $format = 'csv',
    ): Response {
        if (!in_array($format, ['csv', 'json'], true)) {
            return new JsonResponse(['message' => 'The format must be csv or json.'], Response::HTTP_BAD_REQUEST);
        }

        $response = new StreamedResponse(function () use ($pagination, $format): void {
            $stream = fopen('php://output', 'w');
            if (false === $stream) {
                return;
            }
            'csv' === $format
                ? $this->exporter->writeCsv($pagination, $stream)
                : $this->exporter->writeJson($pagination, $stream);
            fclose($stream);
        });

        $filename = sprintf('dmarc-records-%s.%s', gmdate('Y-m-d'), $format);
        $response->headers->set('Content-Type', 'csv' === $format ? 'text/csv; charset=utf-8' : 'application/json');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition('attachment', $filename));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
