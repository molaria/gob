<?php

namespace Drupal\gob_attendance\Controller;

use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Shows an issued invoice to the administrator.
 */
class InvoicePdfController extends ControllerBase {

  public function show(int $number): Response {
    $invoice = \Drupal::service('gob_attendance.invoices')->load($number);
    if (!$invoice) {
      throw new NotFoundHttpException();
    }
    return new Response($invoice->pdf, 200, [
      'Content-Type' => 'application/pdf',
      'Content-Disposition' => "inline; filename=\"faktura-$number.pdf\"",
      'Cache-Control' => 'private, no-store',
    ]);
  }

}
