<?php

namespace Drupal\gob_utskick\Controller;

use Dompdf\Dompdf;
use Dompdf\Options;
use Drupal\Component\Utility\Html;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Extension\ThemeExtensionList;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Render\RendererInterface;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Delivers an Utskick letter as a PDF.
 */
class UtskickPdfController extends ControllerBase {

  /**
   * Tags kept from the letter; everything else is unwrapped to its text.
   */
  protected const TAGS = [
    'p', 'br', 'strong', 'b', 'em', 'i', 'u', 'a', 'ul', 'ol', 'li', 'blockquote', 'hr',
    'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'table', 'thead', 'tbody', 'tr', 'td', 'th',
  ];

  public function __construct(
    protected RendererInterface $renderer,
    protected DateFormatterInterface $dateFormatter,
    protected FileSystemInterface $fileSystem,
    protected ThemeExtensionList $themeList,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('renderer'),
      $container->get('date.formatter'),
      $container->get('file_system'),
      $container->get('extension.list.theme'),
    );
  }

  /**
   * Builds the PDF and sends it as a download.
   */
  public function download(NodeInterface $node): Response {
    if ($node->bundle() !== 'internt' || !$node->isPublished() || $node->get('body')->isEmpty()) {
      throw new NotFoundHttpException();
    }

    $module_dir = dirname(__DIR__, 2);
    $font_dir = DRUPAL_ROOT . '/' . $this->themeList->getPath('gob') . '/lib/pdfjs/standard_fonts';
    $build = [
      '#theme' => 'gob_utskick_pdf',
      '#title' => $this->withoutEmoji($node->label()),
      '#date' => $this->dateFormatter->format($node->getCreatedTime(), 'custom', 'j F Y', 'Europe/Stockholm'),
      '#body' => Markup::create($this->cleanBody((string) $node->get('body')->processed)),
      '#logo' => $module_dir . '/images/logotyp.png',
      '#font_dir' => $font_dir,
    ];
    $html = (string) $this->renderer->renderInIsolation($build);

    // dompdf stores prepared font metrics; vendor/ is not writable on the
    // server, so they go to the site's temporary directory.
    $cache = 'temporary://gob_utskick';
    $this->fileSystem->prepareDirectory($cache, FileSystemInterface::CREATE_DIRECTORY);
    $cache = $this->fileSystem->realpath($cache);

    $options = new Options();
    $options->setChroot([$module_dir, $font_dir, $cache]);
    $options->setIsRemoteEnabled(FALSE);
    $options->setFontDir($cache);
    $options->setFontCache($cache);
    $options->setTempDir($cache);

    $pdf = new Dompdf($options);
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->render();
    $this->addFooter($pdf);

    $name = str_replace(['/', '\\', '%'], '-', 'Gott och Blandat - ' . $node->label()) . '.pdf';
    $ascii = preg_replace('/[^\x20-\x7e]/', '', strtr($name, ['å' => 'a', 'ä' => 'a', 'ö' => 'o', 'Å' => 'A', 'Ä' => 'A', 'Ö' => 'O']));

    return new Response($pdf->output(), 200, [
      'Content-Type' => 'application/pdf',
      'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name, $ascii),
      'Cache-Control' => 'private, no-store',
    ]);
  }

  /**
   * Sender and page number at the bottom of every page.
   */
  protected function addFooter(Dompdf $pdf): void {
    $canvas = $pdf->getCanvas();
    $metrics = $pdf->getFontMetrics();
    $font = $metrics->getFont('Letter');
    $size = 8.5;
    $grey = [0.39, 0.39, 0.42];
    $margin = 25 / 25.4 * 72;
    $y = $canvas->get_height() - 15 / 25.4 * 72;

    $canvas->page_text($margin, $y, 'Kören Gott och Blandat · gob.betelkyrkan.se', $font, $size, $grey);
    $total = $canvas->get_page_count();
    if ($total > 1) {
      $width = $metrics->getTextWidth("Sida $total av $total", $font, $size);
      $canvas->page_text($canvas->get_width() - $margin - $width, $y, 'Sida {PAGE_NUM} av {PAGE_COUNT}', $font, $size, $grey);
    }
  }

  /**
   * Reduces a pasted letter to plain structure.
   *
   * Letters bring inline styles, icons and wrappers from mail and word
   * processors. Only structure and safe links are kept, so every letter
   * gets the same look, and nothing in it can make dompdf load a file.
   */
  protected function cleanBody(string $html): string {
    $document = Html::load($this->withoutEmoji($html));
    $xpath = new \DOMXPath($document);

    foreach (iterator_to_array($xpath->query('//svg|//script|//style|//img|//comment()|//*[@aria-hidden="true"]')) as $node) {
      $node->parentNode?->removeChild($node);
    }

    foreach (iterator_to_array($xpath->query('//body//*')) as $element) {
      $href = $element->getAttribute('href');
      foreach (iterator_to_array($element->attributes) as $attribute) {
        $element->removeAttribute($attribute->nodeName);
      }
      if ($element->nodeName === 'a' && preg_match('#^(https?://|mailto:|tel:)#i', $href)) {
        $element->setAttribute('href', $href);
      }
      if ($element->nodeName === 'table') {
        $element->setAttribute('class', 'letter');
      }
      if (!in_array($element->nodeName, self::TAGS, TRUE)) {
        while ($element->firstChild) {
          $element->parentNode->insertBefore($element->firstChild, $element);
        }
        $element->parentNode->removeChild($element);
      }
    }

    // Blank lines typed as empty paragraphs; the style sets the spacing.
    foreach (iterator_to_array($xpath->query('//p|//h1|//h2|//h3|//h4|//h5|//h6')) as $element) {
      if (preg_match('/^[\s\x{00A0}]*$/u', $element->textContent)) {
        $element->parentNode->removeChild($element);
      }
    }

    return Html::serialize($document);
  }

  /**
   * Removes emoji, which the letter's typeface would show as empty boxes.
   */
  protected function withoutEmoji(string $text): string {
    return preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}\x{200D}]+[ \x{00A0}]?/u', '', $text);
  }

}
