<?php

namespace App\Mail;

use App\Models\CfdiInvoice;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Envía el CFDI ya timbrado (XML + PDF) al correo del receptor.
 * Solo se manda cuando hay UUID: una factura pendiente de timbrar
 * no tiene validez fiscal y no se envía como si la tuviera.
 */
class CfdiTimbradaMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public CfdiInvoice $invoice) {}

    public function envelope(): Envelope
    {
        $tipo = $this->invoice->tipo === 'P' ? 'Complemento de pago' : 'Factura';

        return new Envelope(
            subject: "{$tipo} {$this->invoice->serie}-{$this->invoice->folio} — {$this->invoice->emisor_nombre}",
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.cfdi-timbrada');
    }

    /** @return array<int, Attachment> */
    public function attachments(): array
    {
        $invoice = $this->invoice->loadMissing(['items', 'payments.documents']);
        $base = "CFDI-{$invoice->serie}{$invoice->folio}";
        $attachments = [];

        if ($invoice->xml_timbrado) {
            $attachments[] = Attachment::fromData(
                fn () => $invoice->xml_timbrado,
                "{$base}.xml",
            )->withMime('application/xml');
        }

        $attachments[] = Attachment::fromData(
            fn () => Pdf::loadView('cfdi.pdf', ['invoice' => $invoice])->output(),
            "{$base}.pdf",
        )->withMime('application/pdf');

        return $attachments;
    }
}
