<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Reports\Pdf\PdfRenderer;
use App\Reports\PdfReport;
use App\Reports\ReportContext;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /reports/{report}.pdf?<the page's own filters>
 *
 * One entry point for every PDF export. On each request: the report's
 * permission is re-checked, the company and branches come from the
 * server-side tenant context only (never from the query string), filters
 * are validated, and exports above config('reports.pdf.max_rows') are
 * refused before anything is rendered. The PDF is streamed from memory
 * as a private, non-cacheable attachment (no file is stored).
 */
class ReportPdfController extends Controller
{
    public function __invoke(Request $request, string $report, TenantContext $tenant, TenantResolver $resolver, PdfRenderer $renderer): Response
    {
        $class = config('reports.pdf.reports.'.$report);
        abort_unless(is_string($class) && is_subclass_of($class, PdfReport::class), 404);

        /** @var PdfReport $export */
        $export = app($class);
        $user = $request->user();
        abort_unless($export->permitted($user), 403);

        $input = $request->validate($export->rules());
        $membership = $tenant->membership() ?? abort(403);
        $context = new ReportContext($tenant->company(), $tenant->branch(), $user, $membership, $resolver->accessibleBranches($membership));

        $max = (int) config('reports.pdf.max_rows', 20000);
        $rows = $export->rowCount($context, $input);
        if ($rows > $max) {
            // back to the report page, but never to another site (the Referer header is client-supplied)
            $previous = url()->previous();
            $target = str_starts_with($previous, rtrim($request->getSchemeAndHttpHost(), '/').'/') ? $previous : route('dashboard');

            return redirect()->to($target)->with('error', __('This PDF would have :rows rows, more than the :max allowed. Narrow the filters (period, branch, category, search) and download again.', [
                'rows' => number_format($rows), 'max' => number_format($max),
            ]));
        }

        @set_time_limit((int) config('reports.pdf.time_limit', 180));
        $document = $export->document($context, $input);
        $bytes = $renderer->render($document, $context);

        $name = Str::slug($document->filename.' '.$document->scope).'-'.now()->setTimezone($context->timezone())->format('Ymd-Hi').'.pdf';

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Content-Length' => (string) strlen($bytes),
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
