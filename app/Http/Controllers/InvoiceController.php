<?php

namespace App\Http\Controllers;

use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Services\FacturapiClient;
use App\Domain\Billing\Services\InvoiceService;
use App\Domain\Billing\SatCatalog;
use App\Enums\PaymentMethod;
use App\Mail\InvoiceMail;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\Study;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class InvoiceController extends Controller
{
    public function __construct(private InvoiceService $invoices) {}

    /** Listado de facturas emitidas. */
    public function index(Request $request)
    {
        // `client.email` se trae para poder PROPONER a quién se reenvía el CFDI sin una
        // consulta extra por fila (el reenvío es la acción más pedida del listado).
        $invoices = Invoice::with(['client:id,legal_name,tax_id,email', 'payer:id,name', 'emisor:id,name'])
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('type'), fn ($q, $t) => $q->where('type', $t))
            ->latest()
            ->paginate(30)
            ->withQueryString();

        return Inertia::render('Invoices', [
            // La pantalla tiene que SABER si se puede timbrar, para decirlo antes y no
            // después. El error del PAC salía como `[ "FACTURAPI_KEY no configurada." ]` —con
            // corchetes y comillas— encima del modal, que seguía abierto y con el botón activo,
            // invitando a pulsarlo otra vez. Y ese es el estado en que la clínica va a operar
            // hasta que el contador entregue el CSD: no es un error raro, es el día a día.
            'facturacionActiva' => config('services.facturapi.api_key') !== '',
            'invoices' => $invoices,
            'filters' => $request->only(['status', 'type']),
            'payers' => Payer::where('active', true)->orderBy('name')->get(['id', 'name']),
            // Multi-RFC: empresas madre + sus RFC hijos, para elegir con cuál se timbra.
            'emisores' => \App\Models\Emisor::billingOptions(),
            'paymentMethods' => PaymentMethod::options(),
            'regimes' => SatCatalog::regimes(),
            'cfdiUses' => SatCatalog::cfdiUses(),
            'cancelMotives' => SatCatalog::cancelMotives(),
            // Desde qué correo sale el CFDI al reenviarlo. Es un AJUSTE (Configuración),
            // no una constante; la pantalla lo muestra para que se vea qué está configurado.
            'billingFromEmail' => trim((string) \App\Models\Setting::get('billing_from_email', ''))
                ?: (string) config('mail.from.address'),
        ]);
    }

    /** FLUJO A — Factura normal de un cobro existente. */
    public function storeNormal(Request $request)
    {
        $validated = $request->validate([
            'payment_id' => 'required|exists:payments,id',
            // Multi-RFC: con qué RFC del grupo se factura. Ausente = empresa madre (default).
            'emisor_id' => 'nullable|integer|exists:emisores,id',
        ]);
        $client = $this->resolveClient($request);
        $payment = Payment::findOrFail($validated['payment_id']);

        try {
            $emisor = $this->invoices->resolveEmisor($validated['emisor_id'] ?? null);
            $invoice = $this->invoices->createNormalInvoice($payment, $client, Auth::user(), $emisor);
        } catch (BillingException $e) {
            return back()->withErrors(['factura' => $e->getMessage()]);
        }

        return back()->with('success', "CFDI timbrado. Folio fiscal {$invoice->uuid}.");
    }

    /** Estudios PENDIENTES de pago de una dependencia, en un rango de fechas (para la concentradora). */
    public function pendingByPayer(Request $request)
    {
        $validated = $request->validate([
            'payer_id' => 'required|exists:payers,id',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
        ]);

        $studies = Study::query()
            ->where('payer_id', $validated['payer_id'])
            ->whereDoesntHave('payments') // pendiente = sin pago (verdad del cobro)
            ->when($validated['start_date'] ?? null, fn ($q, $d) => $q->whereDate('study_date', '>=', $d))
            ->when($validated['end_date'] ?? null, fn ($q, $d) => $q->whereDate('study_date', '<=', $d))
            // La cuenta necesita el servicio COMPLETO (tasa de IVA y modo de cobro), los cargos y
            // los pagos: así no se hace una consulta por estudio.
            ->with(['patient:id,first_name,paternal_last_name,maternal_last_name', 'costs.studyType', 'studyTypes', 'payments',
                'charges' => fn ($q) => $q->whereNull('voided_at')])
            ->orderBy('study_date')
            ->limit(500)
            ->get();

        // H2 · Lo que se cobrará de cada estudio lo calcula el SERVIDOR con la misma cuenta que caja
        // y que la concentradora timbra (InvoiceService::cuentaConcentradora). Antes era
        // Σ study_costs.price y el navegador le sumaba el 16 %.
        $cuenta = $this->invoices->cuentaConcentradora($studies);
        $rows = $studies->map(fn (Study $s) => [
            'id' => $s->id,
            'study_date' => $s->study_date,
            'patient' => $s->patient?->full_name,
            'services' => $s->costs->map(fn ($c) => $c->studyType?->name)->filter()->values(),
            ...$cuenta['por_estudio'][(int) $s->id],
        ])->values();

        return response()->json([
            'studies' => $rows,
            'subtotal' => round($cuenta['subtotal'], 2),
            'tax' => $cuenta['tax'],
            'total' => $cuenta['total'],
        ]);
    }

    /**
     * H2 · Vista previa de la concentradora para los estudios SELECCIONADOS: subtotal, IVA por tasa
     * y total calculados por el servidor exactamente como los cobra y timbra `createConcentradora`
     * (misma validación, misma cuenta). La pantalla no calcula IVA. No escribe nada.
     */
    public function previewConcentradora(Request $request)
    {
        // Esta app solo responde JSON automático en `api/*`: los 422 se arman aquí.
        $v = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'payer_id' => 'required|integer|exists:payers,id',
            'study_ids' => 'required|array|min:1|max:500',
            'study_ids.*' => 'integer|exists:studies,id',
        ]);
        if ($v->fails()) {
            return response()->json(['message' => $v->errors()->first(), 'errors' => $v->errors()], 422);
        }
        $data = $v->validated();

        try {
            $studies = $this->invoices->estudiosParaConcentradora((int) $data['payer_id'], array_map('intval', $data['study_ids']));
        } catch (BillingException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $cuenta = $this->invoices->cuentaConcentradora($studies);

        return response()->json([
            'studies' => $studies->count(),
            'subtotal' => round($cuenta['subtotal'], 2),
            'tax' => $cuenta['tax'],
            'total' => $cuenta['total'],
            'breakdown' => $cuenta['breakdown'],
        ]);
    }

    /** FLUJO B — Factura concentradora de una dependencia. */
    public function storeConcentradora(Request $request)
    {
        $validated = $request->validate([
            'payer_id' => 'required|exists:payers,id',
            'study_ids' => 'required|array|min:1',
            'study_ids.*' => 'integer|exists:studies,id',
            'payment_method' => 'required|string',
            'notes' => 'nullable|string|max:500',
            'emisor_id' => 'nullable|integer|exists:emisores,id',
        ]);
        $client = $this->resolveClient($request);

        try {
            $invoice = $this->invoices->createConcentradora(
                (int) $validated['payer_id'],
                $validated['study_ids'],
                $client,
                $validated['payment_method'],
                Auth::user(),
                $validated['notes'] ?? null,
                $this->invoices->resolveEmisor($validated['emisor_id'] ?? null),
            );
        } catch (BillingException $e) {
            return back()->withErrors(['factura' => $e->getMessage()]);
        }

        // El cobro ya quedó firme (estudios pagados). El timbrado pudo quedar pendiente si
        // Facturapi no está configurado: lo informamos sin fingir un folio fiscal inexistente.
        if ($invoice->status === \App\Models\Invoice::STATUS_STAMPED) {
            return back()->with('success', "Factura concentradora timbrada. Folio fiscal {$invoice->uuid}.");
        }

        return back()->with('success', 'Cobro de dependencia registrado: los estudios quedaron pagados. El timbrado CFDI quedó pendiente (revisa la configuración de Facturapi) y se puede reintentar.');
    }

    /** Cobros de PÚBLICO EN GENERAL, pagados y SIN factura, de un día (para la factura global). */
    public function globalPending(Request $request)
    {
        $validated = $request->validate([
            'date' => 'nullable|date',
            'branch_id' => 'nullable|exists:branches,id',
        ]);
        $date = $validated['date'] ?? now()->toDateString();
        $publico = Payer::where('name', 'like', '%Público en General%')->first();
        if (! $publico) {
            return response()->json(['payments' => [], 'total' => 0]);
        }

        $payments = Payment::query()
            ->whereDate('created_at', $date)
            ->whereHas('studies', fn ($q) => $q->where('payer_id', $publico->id))
            ->whereDoesntHave('invoices', fn ($q) => $q->where('status', Invoice::STATUS_STAMPED))
            ->when($validated['branch_id'] ?? null, fn ($q, $b) => $q->where('branch_id', $b))
            ->with([
                'studies.patient:id,first_name,paternal_last_name,maternal_last_name',
                'categories.studyType:id,name',
                'branch:id,name',
                'tenders',
            ])
            ->orderBy('id')
            ->limit(500)
            ->get()
            ->map(function (Payment $p) {
                // F2 · base por tasa de cada renglón (un renglón anterior a F2 es 16 %).
                $bases = [];
                foreach ($p->categories as $c) {
                    $k = \App\Support\Iva::key($c->ivaRate());
                    $bases[$k] = ($bases[$k] ?? 0.0) + (float) $c->amount;
                }
                $conIva = 0.0;
                foreach ($bases as $k => $b) {
                    $conIva += $b * (1 + (float) $k);
                }
                // P2 · El canje de puntos NO se factura (es descuento, no pago). El
                // importe que se ofrece para la global es el FACTURABLE, para que el
                // número que ve la caja sea el que va a salir timbrado.
                $canje = round((float) $p->tenders
                    ->where('method', PaymentMethod::PUNTOS->value)->sum('amount'), 2);

                return [
                    'id' => $p->id,
                    'patient' => optional($p->studies->first())->patient?->full_name,
                    'branch' => $p->branch?->name,
                    'services' => $p->categories->map(fn ($c) => $c->studyType?->name)->filter()->values(),
                    'points' => $canje,
                    'total' => round($conIva - $canje, 2),
                ];
            })
            // Un cobro pagado ÍNTEGRO con puntos no tiene importe facturable: no se
            // ofrece siquiera, para que nadie lo seleccione y choque contra el candado.
            ->filter(fn (array $row) => $row['total'] > 0.009)
            ->values();

        return response()->json(['payments' => $payments, 'total' => round($payments->sum('total'), 2)]);
    }

    /** FLUJO C — Timbra la factura global de Público en General de los cobros seleccionados. */
    public function storeGlobal(Request $request)
    {
        $validated = $request->validate([
            'payment_ids' => 'required|array|min:1',
            'payment_ids.*' => 'integer|exists:payments,id',
            'date' => 'required|date',
            'emisor_id' => 'nullable|integer|exists:emisores,id',
        ]);

        try {
            $invoice = $this->invoices->createGlobal(
                $validated['payment_ids'],
                \Carbon\Carbon::parse($validated['date']),
                Auth::user(),
                $this->invoices->resolveEmisor($validated['emisor_id'] ?? null),
            );
        } catch (BillingException $e) {
            return back()->withErrors(['factura' => $e->getMessage()]);
        }

        if ($invoice->status === Invoice::STATUS_STAMPED) {
            return back()->with('success', "Factura global timbrada ({$invoice->payments()->count()} cobro(s)). Folio fiscal {$invoice->uuid}.");
        }

        return back()->withErrors(['factura' => $invoice->last_error ?: 'No se pudo timbrar la factura global.']);
    }

    /** Cancela un CFDI ante el SAT. */
    public function cancel(Request $request, Invoice $invoice)
    {
        $validated = $request->validate([
            'motive' => 'required|in:01,02,03,04',
            'substitution' => 'nullable|string',
        ]);

        try {
            $this->invoices->cancel($invoice, $validated['motive'], Auth::user(), $validated['substitution'] ?? null);
        } catch (BillingException $e) {
            return back()->withErrors(['factura' => $e->getMessage()]);
        }

        return back()->with('success', 'CFDI cancelado ante el SAT.');
    }

    public function downloadPdf(Invoice $invoice, FacturapiClient $facturapi)
    {
        return $this->download($invoice, 'pdf', 'application/pdf', $facturapi);
    }

    public function downloadXml(Invoice $invoice, FacturapiClient $facturapi)
    {
        return $this->download($invoice, 'xml', 'application/xml', $facturapi);
    }

    private function download(Invoice $invoice, string $ext, string $mime, FacturapiClient $facturapi)
    {
        $disk = config('filesystems.uploads_disk', 'local');
        $path = $ext === 'pdf' ? $invoice->pdf_path : $invoice->xml_path;

        if ($path && Storage::disk($disk)->exists($path)) {
            $contents = Storage::disk($disk)->get($path);
        } elseif ($invoice->facturapi_invoice_id) {
            $contents = $ext === 'pdf'
                ? $facturapi->downloadInvoicePdf($invoice->facturapi_invoice_id)
                : $facturapi->downloadInvoiceXml($invoice->facturapi_invoice_id);
        } else {
            abort(404);
        }

        return response($contents, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'attachment; filename="CFDI-'.($invoice->uuid ?? $invoice->id).".{$ext}\"",
        ]);
    }

    /**
     * REENVÍA el CFDI por correo con PDF y XML adjuntos (§3 de la spec de la clínica).
     *
     * Antes esto delegaba en Facturapi: el correo salía del dominio de Facturapi y SIEMPRE
     * al correo que trajera el cliente registrado. Dos problemas reales de mostrador:
     *  1. La clínica quiere que su CFDI salga de SU cuenta de facturación. La dirección es
     *     un AJUSTE (`billing_from_email`, Configuración), no una constante.
     *  2. «Reenviar» casi siempre es «mándamela a OTRO correo» (el contador del paciente).
     *     Ahora se acepta un destinatario; sin él se usa el del receptor fiscal.
     * El destinatario no se guarda en el cliente: el CFDI ya está timbrado y su receptor es
     * inmutable; cambiar el correo de facturación es otra decisión, no un efecto colateral.
     */
    public function email(Request $request, Invoice $invoice, FacturapiClient $facturapi)
    {
        if (! $invoice->facturapi_invoice_id) {
            return back()->withErrors(['factura' => 'La factura no está timbrada.']);
        }

        $to = $request->validate([
            'email' => 'nullable|email|max:255',
        ])['email'] ?? null;
        $to = $to ?: $invoice->client?->email;

        if (! $to) {
            return back()->withErrors(['factura' => 'No hay correo del receptor: captura a quién se le envía.']);
        }

        try {
            $files = $this->invoiceFiles($invoice, $facturapi);
        } catch (BillingException $e) {
            return back()->withErrors(['factura' => $e->getMessage()]);
        }

        Mail::to($to)->send(new InvoiceMail($invoice->loadMissing('client'), $files));

        return back()->with('success', "CFDI enviado a {$to}.");
    }

    /**
     * PDF y XML del CFDI para adjuntar: primero la copia local (la que se guardó al
     * timbrar), y solo si falta se pide a Facturapi. El XML es el que vale ante el SAT.
     *
     * @return array<string, string> nombre de archivo => contenido
     */
    private function invoiceFiles(Invoice $invoice, FacturapiClient $facturapi): array
    {
        $disk = Storage::disk(config('filesystems.uploads_disk', 'local'));
        $base = 'CFDI-'.($invoice->uuid ?: $invoice->id);
        $files = [];

        foreach (['pdf' => $invoice->pdf_path, 'xml' => $invoice->xml_path] as $ext => $path) {
            if ($path && $disk->exists($path)) {
                $files["{$base}.{$ext}"] = $disk->get($path);

                continue;
            }
            $files["{$base}.{$ext}"] = $ext === 'pdf'
                ? $facturapi->downloadInvoicePdf($invoice->facturapi_invoice_id)
                : $facturapi->downloadInvoiceXml($invoice->facturapi_invoice_id);
        }

        return $files;
    }

    /**
     * Resuelve el cliente: existente (client_id) o nuevo (datos fiscales). Si cliente=paciente,
     * el frontend ya prellenó; aquí solo se crea/recupera el receptor fiscal.
     */
    private function resolveClient(Request $request): Client
    {
        if ($request->filled('client_id')) {
            return Client::findOrFail($request->integer('client_id'));
        }

        $data = $request->validate([
            'client.legal_name' => 'required|string|max:255',
            'client.tax_id' => 'required|string|max:13',
            'client.tax_system' => 'required|string|max:8',
            'client.zip' => 'required|string|size:5',
            'client.email' => 'nullable|email|max:255',
            'client.default_cfdi_use' => 'required|string|max:8',
            'client.patient_id' => 'nullable|exists:patients,id',
            'client.payer_id' => 'nullable|exists:payers,id',
        ])['client'];
        $data['created_by'] = Auth::id();

        return Client::create($data);
    }
}
