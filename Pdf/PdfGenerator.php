<?php

/**
 * @package "PDF" Addon for Elkarte
 * @author Spuds
 * @copyright (c) 2011-2026 Spuds
 * @license BSD http://opensource.org/licenses/BSD-3-Clause
 *
 * @version 2.0.0
 *
 */

namespace Addons\Pdf;

use Addons\Levertine\Source\Model\Item;
use ElkArte\ext\Pdf\tFPDF;
use ElkArte\Graphics\Image;
use ElkArte\Graphics\Manipulators\Gd2;
use ElkArte\Graphics\Manipulators\ImageMagick;
use Imagick;

class PdfGenerator extends tFPDF
{
	use PdfTableRenderer;

	/** The gap between inline images and text, in millimeters. */
	private const INLINE_IMAGE_GAP = 0.8;
	/** The minimum width of text next to an inline image, in millimeters. */
	private const MINIMUM_IMAGE_TEXT_WIDTH = 30;
	/** The monospace font to use. */
	private const MONOSPACE_FONT = 'dejavumono';
	/** The padding for callout boxes, in millimeters. */
	private const CALLOUT_PADDING = 2.0;
	/** Top of the usable area after the page header */
	private float $pageBodyTop = 0;
	/** Current href src */
	private string $_href = '';
	/** Tallest image in a line */
	private int $image_height = 0;
	/** Page width less margins */
	private int $page_width = 0;
	/** Page height less margins */
	private int $page_height = 0;
	/** Current blockquote nesting depth */
	private int $in_quote = 0;
	/** Top of the quote border on the current page */
	private float $quote_start_y = 0;
	private float $quoteLeft = 0;
	private int $quoteCalloutDepth = 0;
	/** @var list<array{left: float, top: float}> Open callout boxes */
	private array $callouts = [];
	/** Line height for breaks etc */
	private int $line_height = 4;
	/** The HTML that will be parsed */
	private string $html = '';
	/** If this the first node, used to prevent excess whitespace at the start */
	private bool $_first_node = true;
	/** Image types we support */
	private array $_validImageTypes = [1 => 'gif', 2 => 'jpg', 3 => 'png', 9 => 'jpg'];
	/** Holds html object from dom parser str_get_html */
	private \DOMDocument $doc;
	/** Holds loaded image data */
	private string $image_data;
	/** @var array|bool Holds results of getimagesize */
	private $image_info = [];
	/** Primary font face to use in the PDF, 'DejaVu' or 'OpenSans' */
	private string $font_face = 'OpenSans';
	/** Temp file if needed for image manipulations */
	private string $temp_file = '';
	/** holds attachment array data for a single message */
	private array $attachments = [];
	/** holds ids of ILA attachments we have used */
	private array $dontShowBelow = [];
	/** current line height position, used to force linebreak on the next image */
	private int $ila_height = 0;
	/** Right edge of the current row of inline attachment images. */
	private float $ilaRight = 0;
	/** Tracks usage of ila style images so we clear after the last one */
	private int $ila_image_count = -1;
	/** Counts open inline formatting tags by PDF style. */
	private array $styleDepth = ['b' => 0, 'i' => 0, 'u' => 0, 's' => 0];
	/** Tracks ul/ol nesting depth to suppress spurious <p> line breaks inside list items */
	private int $in_list = 0;
	/** default font size */
	private $font_size = 9;
	/** default left margin, used to restore value when floats are involved (ila) */
	private $default_lMargin;

	/**
	 * Sets the default left margin value.
	 *
	 * @param int $margin The default left margin to be applied.
	 * @return void
	 */
	public function SetDefault_lMargin($margin)
	{
		$this->default_lMargin = $margin;
	}

	/**
	 * Converts a block of HTML to appropriate fPDF commands
	 *
	 * @param string $html
	 */
	public function write_html(string $html): void
	{
		// Prepare the html for PDF-ifiing
		$this->html = $html;
		[$tables, $inlineCode] = $this->_prepare_html();

		// Set the default font family
		$this->SetFont($this->font_face, '', $this->font_size);

		// Split up all the tags
		$tags = preg_split('~<(.*?)>~', $this->html, -1, PREG_SPLIT_DELIM_CAPTURE);

		$textEnd = null;
		$pendingSpace = false;
		$whitespace = " \t\r\n\f";
		foreach ($tags as $i => $tag)
		{
			$isCode = $i % 2 !== 0 && isset($inlineCode[$tag]);
			if ($isCode)
			{
				$tag = $inlineCode[$tag];
			}
			elseif ($i % 2 !== 0)
			{
				$this->processTag($tag, $tables);
				continue;
			}

			$leftTrimmed = ltrim($tag, $whitespace);
			$text = rtrim($leftTrimmed, $whitespace);
			if ($text === '')
			{
				$pendingSpace = $pendingSpace || $tag !== '';
				continue;
			}

			$spaceBefore = $pendingSpace || $leftTrimmed !== $tag;
			$pendingSpace = $text !== $leftTrimmed;

			// Preserve one HTML space between text runs when no line break or image moved the cursor.
			if ($spaceBefore && $textEnd === [$this->page, $this->x, $this->y])
			{
				$text = ' ' . $text;
			}

			if ($isCode)
			{
				$font = [$this->FontFamily, $this->getTextStyle()];
				$this->loadMonospaceFont();
				$this->SetFont(self::MONOSPACE_FONT, str_replace(['B', 'I'], '', $font[1]));
			}

			if ($this->_href)
			{
				$this->_add_link($this->_href, $text);
			}
			else
			{
				$this->Write($this->line_height, $text);
			}

			if ($isCode)
			{
				$this->SetFont(...$font);
			}

			$textEnd = [$this->page, $this->x, $this->y];
		}
	}

	/**
	 * Keep wrapped text clear of the current image row.
	 */
	public function Write($h, $txt, $link = '')
	{
		if ($this->InHeader || $this->InFooter || $this->y >= $this->ila_height || $this->lMargin >= $this->ilaRight)
		{
			parent::Write($h, $txt, $link);
			return;
		}

		if ($this->w - $this->rMargin - $this->ilaRight < self::MINIMUM_IMAGE_TEXT_WIDTH)
		{
			$this->clearImageRow();
			parent::Write($h, $txt, $link);
			return;
		}

		$left = $this->lMargin;
		$page = $this->page;
		$this->SetLeftMargin($this->ilaRight);
		try
		{
			parent::Write($h, $txt, $link);
		}
		finally
		{
			if ($this->page === $page)
			{
				$this->SetLeftMargin($left);
			}
		}
	}

	/**
	 * Clears the current row of inline images, moving the cursor to the next line.
	 */
	private function clearImageRow(): void
	{
		$this->SetLeftMargin($this->bodyLeftMargin());
		$this->Ln($this->ila_height - $this->y);
		$this->ila_height = 0;
	}

	/**
	 * Processes an HTML tag.
	 *
	 * @param string $tag The tag to process
	 * @param array<string, \DOMElement> $tables Tables keyed by their HTML placeholder
	 */
	private function processTag(string $tag, array $tables): void
	{
		if ($tag[0] === '/')
		{
			$this->_close_tag(trim(substr($tag, 1)));
		}
		else
		{
			// Opening Tag
			$tagItems = explode(' ', $tag);
			$tag = array_shift($tagItems);

			// Extract any attributes
			$attr = [];
			foreach ($tagItems as $value)
			{
				if (preg_match('~([^=]*)=["\']?([^"\']*)~', $value, $tagAttr))
				{
					$attr[strtolower($tagAttr[1])] = $tagAttr[2];
				}
			}

			if ($tag === 'pdf-table')
			{
				if (isset($tables[$attr['id'] ?? '']))
				{
					$this->renderTable($tables[$attr['id']]);
				}

				return;
			}

			$this->_open_tag($tag, $attr);
		}
	}

	/**
	 * Cleans up the HTML and collects tables for block rendering.
	 *
	 * @return array{array<string, \DOMElement>, array<string, string>}
	 */
	private function _prepare_html(): array
	{
		global $context;

		// If this message has Levertine gallery images, render them now
		if (!empty($context['lgal_embeds']))
		{
			$context['lgal_embeds']->processPBE($this->html);
		}

		// Add "tabs" for the code blocks
		$this->html = str_replace('<span class="tab"></span>', '    ', $this->html);

		// Create a new instance of DOMDocument
		$this->doc = new \DOMDocument();
		$current = libxml_use_internal_errors(true);

		// Load the HTML into the instance (note HTML5 is used in markup but not supported by DOMDocument)
		$this->doc->loadHTML(htmlspecialchars_decode(htmlentities($this->html)), LIBXML_NOERROR);

		// Set the error handle back, clear any errors
		libxml_use_internal_errors($current);
		libxml_clear_errors();

		// Table attachments can still appear below the post.
		$tables = $this->extractTables();

		// Prepare callout blocks for PDF rendering by converting them to custom PDF elements.
		$this->prepareCallouts();

		// Inline code blocks are extracted and replaced with placeholders.
		$inlineCode = $this->extractInlineCode();

		// ILA's will be shown in the post-text, but only left aligned
		$this->_prepare_ila();

		// Galleries are kind of special, see this function for ways to deal with them
		$this->_prepare_gallery();

		// Save the updated HTML from the instance, remove the DOCTYPE, HTML and body tags automatically added
		$this->html = preg_replace('~<(?:!DOCTYPE|/?(?:html|body))[^>]*>\s*~i', '', $this->doc->saveHTML());

		// Clean & Strip the rest for proper printing
		$this->html = html_entity_decode(un_htmlspecialchars($this->html), ENT_QUOTES, 'UTF-8');
		$this->html = strip_tags($this->html, '<a><img><div><p><br><blockquote><cite><pre><ol><ul><li><hr><b><i><u><strong><em><del><s><strike><pdf-table><pdf-code><pdf-callout><pdf-callout-title>');

		return [$tables, $inlineCode];
	}

	/**
	 * Prepares callout blocks for PDF rendering by converting them to custom PDF elements.
	 */
	private function prepareCallouts(): void
	{
		$xpath = new \DOMXPath($this->doc);
		$box = "div[contains(concat(' ', normalize-space(@class), ' '), ' bbc_callout ')]";
		$title = "p[contains(concat(' ', normalize-space(@class), ' '), ' bbc_callout_title ')]";
		foreach ($xpath->query("//$box/$title | //$box") as $node)
		{
			$replacement = $this->doc->createElement($node->tagName === 'div' ? 'pdf-callout' : 'pdf-callout-title');
			while ($node->firstChild !== null)
			{
				$replacement->appendChild($node->firstChild);
			}
			$node->parentNode->replaceChild($replacement, $node);
		}
	}

	/**
	 * Extracts inline code blocks from the HTML and replaces them with placeholders.
	 *
	 * @return array<string, string> An associative array mapping placeholders to their corresponding code content.
	 */
	private function extractInlineCode(): array
	{
		$code = [];
		$xpath = new \DOMXPath($this->doc);
		$class = "contains(concat(' ', normalize-space(@class), ' '), ' bbc_code_inline ')";
		foreach ($xpath->query("//span[$class][not(ancestor::span[$class])]") as $span)
		{
			$id = bin2hex(random_bytes(8));
			$placeholder = $this->doc->createElement('pdf-code');
			$placeholder->setAttribute('id', $id);
			$code['pdf-code id="' . $id . '"'] = $span->textContent;
			$span->parentNode->replaceChild($placeholder, $span);
		}

		return $code;
	}

	/**
	 * Used to convert opening HTML tags to a corresponding fPDF style
	 *
	 * @param string $tag
	 * @param array $attr
	 */
	private function _open_tag(string $tag, array $attr): void
	{
		$tag = strtolower($tag);

		// Opening tag
		switch ($tag)
		{
			case 'strong':
			case 'b':
				$this->_set_style('b', true);
				break;
			case 'pre':
				// Preformatted, like a code block
				$this->loadMonospaceFont();
				$this->SetFont(self::MONOSPACE_FONT, '', $this->font_size - 1);
				$this->Ln($this->line_height);
				$this->_draw_line();
				break;
			case 'blockquote':
				$this->Ln(max($this->line_height, $this->ila_height - $this->y));
				$this->ila_height = 0;
				if ($this->in_quote === 0)
				{
					$this->quote_start_y = $this->y;
					$this->quoteLeft = $this->bodyLeftMargin();
					$this->quoteCalloutDepth = count($this->callouts);
					$this->_elk_set_text_color(100, 100, 45);
					$this->SetFont($this->font_face, $this->inlineStyle(), $this->font_size - .5);
				}
				$this->in_quote++;
				$this->SetLeftMargin($this->bodyLeftMargin());
				$this->SetX($this->lMargin);
				break;
			case 'i':
			case 'em':
				$this->_set_style('i', true);
				break;
			case 'u':
				$this->_set_style('u', true);
				break;
			case 'del':
			case 's':
			case 'strike':
				$this->_set_style('s', true);
				break;
			case 'a':
				if (isset($attr['class']) && str_contains($attr['class'], 'codeoperation'))
				{
					break;
				}

				$this->_href = $attr['href'];
				break;
			case 'img':
				$this->_add_image($attr);
				break;
			case 'ul':
			case 'ol':
				$this->in_list++;
				$this->line_height = 6;
				break;
			case 'li':
				$this->SetTextColor(190, 0, 0);
				$this->Write($this->line_height, '     • ');
				$this->_elk_set_text_color(-1);
				break;
			case 'br':
				$this->SetLeftMargin($this->bodyLeftMargin());
				$this->Ln(max($this->ila_height - $this->y, $this->line_height));
				break;
			case 'pdf-callout':
				$this->openCallout();
				break;
			case 'pdf-callout-title':
				$this->_set_style('b', true);
				break;
			case 'p':
				if (!$this->_first_node)
				{
					if ($this->ila_image_count === 0)
					{
						$this->ila_image_count = -1;
					}
					$this->Ln(max($this->ila_height - $this->y, $this->line_height));
					$this->ila_height = 0;
				}
				break;
			case 'div':
				if (in_array('quote-read-more', explode(' ', $attr['class'] ?? ''), true))
				{
					break;
				}

				if (!$this->_first_node)
				{
					if ($this->ila_image_count === 0)
					{
						$this->ila_image_count = -1;
					}
					$this->Ln(max($this->ila_height - $this->y, $this->line_height));
					$this->ila_height = 0;
				}

				if (isset($attr['class']) && str_contains($attr['class'], 'codeheader'))
				{
					$this->_draw_line();
					$this->loadMonospaceFont();
					$this->SetFont(self::MONOSPACE_FONT, '', $this->font_size - .5);
				}
				break;
			case 'hr':
				$this->Ln($this->line_height);
				$this->_draw_line();
				break;
		}

		$this->_first_node = false;
	}

	/**
	 * Convert a closing HTML tag to the corresponding fPDF commands
	 *
	 * @param string $tag
	 */
	private function _close_tag(string $tag): void
	{
		$tag = strtolower($tag);

		switch ($tag)
		{
			// Closing tag
			case 'pdf-callout':
				$this->closeCallout();
				break;
			case 'pdf-callout-title':
				$this->_set_style('b', false);
				$this->Ln($this->line_height);
				break;
			case 'pre':
				$this->SetFont($this->font_face, $this->inlineStyle(), $this->in_quote > 0 ? $this->font_size - .5 : $this->font_size);
				break;
			case 'blockquote':
				if ($this->in_quote === 0)
				{
					break;
				}

				$this->Ln(max($this->line_height, $this->ila_height - $this->y));
				$this->ila_height = 0;
				$this->in_quote--;
				if ($this->in_quote === 0)
				{
					$this->drawQuoteBox(min($this->y, $this->PageBreakTrigger));
					$this->SetFont($this->font_face, $this->inlineStyle(), $this->font_size);
					$this->_elk_set_text_color(0, 0, 0);
				}

				$this->SetLeftMargin($this->bodyLeftMargin());
				$this->Ln($this->line_height);
				break;
			case 'cite':
				if ($this->in_quote > 0)
				{
					$this->Ln($this->line_height);
				}
				break;
			case 'strong':
				$this->_set_style('b', false);
				break;
			case 'em':
				$this->_set_style('i', false);
				break;
			case 'del':
			case 's':
			case 'strike':
				$this->_set_style('s', false);
				break;
			case 'li':
				// Only add a line break if not already at the start of a line.
				// A trailing <br> inside the <li> will have already moved x back to lMargin,
				// so emitting another Ln here would double-space link-only list items.
				if ($this->x > $this->lMargin)
				{
					$this->Ln($this->line_height);
				}
				break;
			case 'b':
			case 'i':
			case 'u':
				$this->_set_style($tag, false);
				break;
			case 'a':
				$this->_href = '';
				break;
			case 'ul':
			case 'ol':
				$this->in_list--;
				$this->line_height = 4;
				break;
		}
	}

	/**
	 * Start a new page
	 */
	public function begin_page(): void
	{
		$this->AddPage();
		$this->_get_page_width();
		$this->_get_page_height();
		$this->ila_height = 0;
		$this->SetLeftMargin($this->default_lMargin);
	}

	/**
	 * Calculates the left margin for the body of the page, taking into account quote and callout nesting.
	 */
	private function bodyLeftMargin(): float
	{
		return $this->default_lMargin + 5 * $this->in_quote + self::CALLOUT_PADDING * count($this->callouts);
	}

	/**
	 * Draws a box around the current quote block if it has content.
	 */
	private function drawQuoteBox(float $bottom): void
	{
		if ($bottom > $this->quote_start_y)
		{
			$this->Rect($this->quoteLeft, $this->quote_start_y, $this->w - $this->rMargin - $this->quoteLeft,
				$bottom - $this->quote_start_y, 'D');
		}
	}

	/**
	 * Opens a new callout box.
	 */
	private function openCallout(): void
	{
		$left = $this->bodyLeftMargin();
		if ($this->x > $left || $this->ila_height > $this->y)
		{
			$this->Ln(max($this->line_height, $this->ila_height - $this->y));
		}
		$this->ila_height = 0;

		if ($this->y + 2 * (self::CALLOUT_PADDING + $this->line_height) > $this->PageBreakTrigger)
		{
			$this->AddPage($this->CurOrientation, $this->CurPageSize, $this->CurRotation);
		}

		$this->callouts[] = ['left' => $left, 'top' => $this->y];
		$this->SetLeftMargin($this->bodyLeftMargin());
		$this->Ln(self::CALLOUT_PADDING);
	}

	/**
	 * Closes the current callout box.
	 */
	private function closeCallout(): void
	{
		$callout = array_pop($this->callouts);
		if ($callout === null)
		{
			return;
		}

		$endOfText = $this->y + ($this->x > $this->lMargin ? $this->line_height : 0);
		$bottom = max($endOfText, $this->ila_height) + self::CALLOUT_PADDING;
		$this->drawCalloutBox($callout, min($bottom, $this->PageBreakTrigger));
		$this->ila_height = 0;
		$this->SetLeftMargin($this->bodyLeftMargin());
		$this->SetY($bottom + self::CALLOUT_PADDING);
	}

	/**
	 * Draws a callout box if it has content.
	 *
	 * @param array{left: float, top: float} $callout The callout box's left and top coordinates.
	 * @param float $bottom The bottom coordinate of the callout box.
	 */
	private function drawCalloutBox(array $callout, float $bottom): void
	{
		if ($bottom > $callout['top'])
		{
			$right = $this->w - max(0, $this->rMargin - self::CALLOUT_PADDING);
			$this->Rect($callout['left'], $callout['top'], $right - $callout['left'], $bottom - $callout['top']);
		}
	}

	/**
	 * Add a text link to the output
	 *
	 * @param string $url
	 * @param string $caption
	 */
	private function _add_link(string $url, string $caption = ''): void
	{
		// Keep the active font and emphasis while adding link decoration.
		$style = $this->getTextStyle();
		$this->SetTextColor(0, 0, 255);
		$this->SetFont('', $style . 'U');
		$this->Write($this->line_height, $caption !== '' ? $caption : ' ', $url);
		$this->SetFont('', $style);
		$this->SetTextColor(-1);
	}

	/**
	 * Finds ILA DNA in the markup and replaces the wrapped <a link+img> with a new
	 * img only tag set to local src for the attachment
	 */
	private function _prepare_ila(): void
	{
		// ILA <img> has class .bbc_img, a below message will have .attachment_image
		$xpath = new \DOMXPath($this->doc);
		$elements = $xpath->query('//a[@id]//img[contains(@class, "bbc_img")]');

		foreach ($elements as $node)
		{
			$parent = $node->parentNode;
			$ilaDetected = str_contains($node->getAttribute('src'), 'dlattach') && $parent->hasAttribute('data-lightboximage');
			if ($ilaDetected)
			{
				$attach_id = $parent->getAttribute('data-lightboximage');
				$attach = $this->find_attachment($attach_id);
				if ($attach !== false)
				{
					$newNode = $this->doc->createElement('img');
					$newNode->setAttribute('src', $attach['filename'] . '.gal');
					$parent->parentNode->replaceChild($newNode, $parent);

					$this->dontShowBelow[$attach['id_attach']] = $attach['id_attach'];
				}
			}

			$this->ila_image_count = empty($this->dontShowBelow) ? -1 : count($this->dontShowBelow);
		}
	}

	/**
	 * Returns the attachment array for a given attachment id
	 *
	 * @param int $id
	 * @return false|mixed
	 */
	private function find_attachment(int $id)
	{
		// id_attach, id_msg, approved, width, height, file_hash, filename, id_folder, mime_type
		foreach ($this->attachments as $attachment)
		{
			if ((int) $attachment['id_attach'] === $id)
			{
				return $attachment;
			}
		}

		return false;
	}

	/**
	 * Process gallery items.  Gets the image filename that will be used to load
	 * locally via _fetch_image().  Sets a .gal extension, used to let _fetch_image
	 * know that it's a local file to load.
	 */
	private function _prepare_gallery(): void
	{
		if (file_exists(SOURCEDIR . '/levgal_src/LevGal-Bootstrap.php'))
		{
			$this->_process_levgal_items();
		}
	}

	/**
	 * Process legal items by replacing a link with an image element.
	 *
	 * This method uses DOMXPath to query for elements with a class containing "levgal".
	 * It then replaces each matching element with a new image element.
	 *
	 * @return void
	 */
	private function _process_levgal_items(): void
	{
		$xpath = new DOMXPath($this->doc);
		$elements = $xpath->query('//a[contains(@class, "levgal")]');

		foreach ($elements as $node)
		{
			$fileName = str_replace('/item/', '/file/', $node->getAttribute('href')) . 'preview/.gal';

			// The fileName will only work for a guest level file, so lets check it ourselfs
			$query = parse_url($node->getAttribute('href'));
			if (preg_match('~^media\/item\/([a-z0-9%-]+\.\d+)?\/?$~i', $query['query'], $matches) === 1)
			{
				[$slug, $id] = explode('.', $matches[1]);

				$itemModel = new Item();
				$item_details = $itemModel->getFileInfoById($id);
				$item_paths = $itemModel->getFilePaths();

				// Do we have a valid item?
				if (!empty($item_details) && !empty($item_paths['preview']) && $item_details['item_slug'] === $slug && $itemModel->isVisible())
				{
					$fileName = $item_paths['preview'] . '.gal';
				}
			}

			$newNode = $this->doc->createElement('img');
			$newNode->setAttribute('src', $fileName);

			$node->parentNode->replaceChild($newNode, $node);
		}
	}

	/**
	 * Sets an attachment array to the class
	 *
	 * @param array $attach
	 */
	public function set_attachments(array $attach): void
	{
		$this->attachments = $attach;
	}

	/**
	 * Inserts images below the post-text
	 * Attempts to place as many on a single line as possible
	 */
	public function add_attachments(): void
	{
		if (!empty($this->ila_height))
		{
			$this->Ln(max($this->ila_height - $this->y, $this->line_height));
		}
		else
		{
			$this->Ln($this->line_height);
		}

		$this->SetLeftMargin($this->default_lMargin);
		$this->_draw_line();
		$this->Ln(2);
		$this->AutoPageBreak = false;
		$image_line = 0;

		foreach ($this->attachments as $attachment)
		{
			if (isset($this->dontShowBelow[$attachment['id_attach']]))
			{
				continue;
			}

			// Trust but verify the mime type
			$info = getMimeType($attachment['filename']);
			if (!empty($info) && $info !== $attachment['mime_type'])
			{
				$attachment['mime_type'] = $info;
			}

			$type = match ($attachment['mime_type'])
			{
				'image/jpeg', 'image/jpg' => 'JPG',
				'image/png' => 'PNG',
				'image/gif' => 'GIF',
				'image/webp' => 'WEBP',
				'image/bmp' => 'BMP',
				default => '',
			};

			// Convert formats tfpdf does not support
			if ($type === 'WEBP' || $type === 'BMP')
			{
				$type = $this->convertImage($attachment, $type);
			}

			// Detect and repair interlaced PNG files.
			if ($type === 'PNG')
			{
				$this->force8bitPNG($attachment);
				$this->deInterlace($attachment);
			}

			// An image type fPDF understands
			if (!empty($type))
			{
				// Scale to fit in our grid as required
				[$attachment['width'], $attachment['height']] = $this->_scale_image($attachment['width'], $attachment['height']);

				// Does it fit on this row?
				$image_line += $attachment['width'];
				if ($image_line >= $this->page_width)
				{
					// New row, move the cursor down to the next row based on the tallest image
					$this->Ln($this->image_height + 2);
					$this->image_height = 0;
					$image_line = $attachment['width'];
				}

				// Does it fit on this page, or is a new one needed?
				if ($this->y + $attachment['height'] > $this->h - 6)
				{
					$this->AddPage();
					$this->image_height = 0;
					$image_line = $attachment['width'];
				}

				$this->image_height = max($this->image_height, $attachment['height']);
				$this->Image($attachment['filename'], $this->x, $this->y, $attachment['width'], $attachment['height'], $type);
				$this->Cell($attachment['width'] + 2, $attachment['height'], '', 0, 0, 'L', false);

				$image_line += 2;

				// Cleanup if needed
				if ($attachment['filename'] === $this->temp_file)
				{
					@unlink($this->temp_file);
				}
			}
		}

		// Last image, move the cursor position to the next row
		$this->Ln($this->image_height);

		$this->AutoPageBreak = true;
	}

	/**
	 * Currently, tfpdf does not support webp or bmp, so we convert those
	 * to PNG (could use JPG as well, but have potential alpha png)
	 *
	 * @param array $attachment
	 * @param string $type
	 * @return string
	 */
	public function convertImage(array &$attachment, string $type): string
	{
		$success = false;

		// webp support on the server?
		$image = new Image($attachment['filename']);
		if ($type === 'WEBP' && !$image->hasWebpSupport())
		{
			return '';
		}

		$this->temp_file = CACHEDIR . '/' . $attachment['file_hash'] . '.gal';
		if (ImageMagick::canUse() || Gd2::canUse())
		{
			$success = $image->saveImage($this->temp_file, IMAGETYPE_PNG);
		}

		if ($success)
		{
			$attachment['filename'] = $this->temp_file;
			$attachment['mime_type'] = 'image/png';

			return 'PNG';
		}

		@unlink($this->temp_file);

		return '';
	}

	/**
	 * The PDF parser only works with none interlaced images.  This will
	 * use GD or Imagick functions to create a new standard image for
	 * insertion.
	 *
	 * @param array $attachment
	 */
	public function deInterlace(array &$attachment): void
	{
		$success = false;

		// Open the file and check the "interlaced" flag at byte 13 of the iHDR
		try
		{
			$handle = fopen($attachment['filename'], 'rb');
			$contents = fread($handle, 32);
			fclose($handle);
		}
		catch (\ElkArte\Exception $e)
		{
			return;
		}

		// The interlace flag is on, try to de-interlace to a temp file
		if (ord($contents[28]) !== 0)
		{
			$image = new Image($attachment['filename']);

			$this->temp_file = CACHEDIR . '/' . $attachment['file_hash'] . '.gal';
			if (ImageMagick::canUse() || Gd2::canUse())
			{
				$success = $image->saveImage($this->temp_file, IMAGETYPE_PNG);
			}
		}

		if ($success)
		{
			$attachment['filename'] = $this->temp_file;
		}
	}

	/**
	 * Converts a 16bit PNG image attachment to an 8-bit PNG format for compatibility.
	 * Transparency is flattened onto a white background since the PDF image
	 * parser does not reliably render alpha channels.
	 *
	 * @param array $attachment Reference to the attachment array containing file details,
	 * including 'file_hash' and 'filename'.
	 * @return void
	 */
	private function force8bitPNG(array &$attachment): void
	{
		$success = false;

		$this->temp_file = CACHEDIR . '/' . $attachment['file_hash'] . '.gal';
		if (ImageMagick::canUse())
		{
			$img = new Imagick($attachment['filename']);
			$img->setImageBackgroundColor(new \ImagickPixel('white'));
			$img->setImageAlphaChannel(Imagick::ALPHACHANNEL_REMOVE);
			$img->setImageDepth(8);
			$img->setImageType(Imagick::IMGTYPE_TRUECOLOR);
			$success = $img->writeImage($this->temp_file);
			$img->clear();
		}
		elseif (GD2::canUse())
		{
			$src = imagecreatefrompng($attachment['filename']);
			if ($src !== false)
			{
				$width = imagesx($src);
				$height = imagesy($src);

				// Composite onto a white truecolor canvas so transparent pixels
				// are rendered white instead of black.
				$img = imagecreatetruecolor($width, $height);
				$white = imagecolorallocate($img, 255, 255, 255);
				imagefilledrectangle($img, 0, 0, $width - 1, $height - 1, $white);
				imagealphablending($img, true);
				imagecopy($img, $src, 0, 0, 0, 0, $width, $height);
				imageinterlace($img, 0);
				$success = imagepng($img, $this->temp_file);

				imagedestroy($src);
				imagedestroy($img);
			}
		}

		if ($success === true)
		{
			$attachment['filename'] = $this->temp_file;
		}
	}

	/**
	 * Determines if the image is a smiley based on its source and class attributes.
	 *
	 * @param string $src The source URL of the image.
	 * @param string $class The class attribute of the image.
	 * @return bool True if the image is a smiley, false otherwise.
	 */
	private function isSmiley(string $src, string $class): bool
	{
		return str_contains($class, 'smiley') || str_contains($src, '/smileys/');
	}

	/**
	 * Inserts images with the left "in line" alignment.  Only one image per line with wrapped text.
	 *
	 * @param array $attr
	 */
	private function _add_image(array $attr): void
	{
		if (isset($attr['src']))
		{
			$this->_fetch_image($attr['src']);

			if (empty($this->image_data) || empty($this->image_info) || !isset($this->_validImageTypes[$this->image_info[2]]))
			{
				$this->ila_image_count--;
				$caption = pathinfo($attr['src']);
				$caption = ' [ ' . (!empty($attr['title']) ? $attr['title'] : $caption['basename']) . ' ] ';
				$this->_add_link($attr['src'], $caption);

				return;
			}

			$isSmiley = $this->isSmiley($attr['src'], $attr['class'] ?? '');

			// Set image attributes
			$this->_setImageAttr($attr);
			[$thumbwidth, $thumbheight] = $this->_scale_image((int) $attr['width'], (int) $attr['height'], $isSmiley);

			$smiley = $isSmiley || $thumbheight < 10;

			if ($smiley)
			{
				$width = $this->cMargin + self::INLINE_IMAGE_GAP + $thumbwidth;
				$right = $this->w - $this->rMargin;
				if ($this->y < $this->ila_height)
				{
					if ($right - $this->ilaRight < max(self::MINIMUM_IMAGE_TEXT_WIDTH, $width))
					{
						$this->clearImageRow();
					}
					else
					{
						$this->SetX(max($this->x, $this->ilaRight));
					}
				}

				if ($this->x > $this->lMargin && $this->x + $width > $right)
				{
					$this->Ln($this->line_height);
					if ($this->y < $this->ila_height)
					{
						$this->SetX(max($this->x, $this->ilaRight));
					}
				}
			}

			// Check if a new page is needed
			if ($this->y + $thumbheight > $this->PageBreakTrigger)
			{
				$this->AddPage();
				$this->ila_height = 0;
			}

			// Stream wrapper
			$elkimg = 'img' . md5($this->image_data);
			$GLOBALS[$elkimg] = $this->image_data;

			if ($smiley)
			{
				// Vertically center smiley within the current line height
				$yOffset = max(0, ($this->line_height - $thumbheight) / 2);

				// Text rendered by Write() starts one cell margin to the right of the cursor.
				$x = $this->x + ($this->x > $this->lMargin ? self::INLINE_IMAGE_GAP : 0);
				$this->Image('elkimg://' . $elkimg, $x + $this->cMargin, $this->y + $yOffset, $thumbwidth, $thumbheight, $attr['type'] ?? '');

				$this->SetX($x + $thumbwidth + self::INLINE_IMAGE_GAP);
			}
			else
			{
				// Regular image handling with row stacking and margin offsets
				$this->ila_image_count--;

				$fits_beside = ($this->ila_height > 0)
					&& ($this->y <= $this->ila_height)
					&& ($this->x + $thumbwidth + 2 <= $this->default_lMargin + $this->page_width);

				if ($fits_beside)
				{
					$this->ila_height = (int) max($this->ila_height, (int) ceil($this->y + $thumbheight + 2));
				}
				else
				{
					$this->SetLeftMargin($this->bodyLeftMargin());

					if ($this->ila_height > 0 && $this->y < $this->ila_height)
					{
						$this->Ln(max((int) ($this->ila_height - $this->y), $this->line_height));
					}
					elseif ($this->x > $this->lMargin)
					{
						$this->Ln($this->line_height);
					}

					if ($this->y + $thumbheight > $this->PageBreakTrigger)
					{
						$this->AddPage();
					}

					$this->ila_height = (int) ceil($this->y + $thumbheight + 2);
				}

				// Output regular image
				$this->Image('elkimg://' . $elkimg, $this->x + 2, $this->y, $thumbwidth, $thumbheight, $attr['type'] ?? '');
				$this->Cell($thumbwidth + 2, $thumbheight, '', 0, 0, 'L', false);
				$this->ilaRight = $this->x;

				if ($this->ila_image_count > 0)
				{
					$new_margin = $this->lMargin + $thumbwidth + 2;
					$remaining = ($this->default_lMargin + $this->page_width) - $new_margin;

					if ($remaining >= self::MINIMUM_IMAGE_TEXT_WIDTH)
					{
						$this->SetLeftMargin($new_margin);
					}
					else
					{
						$this->SetLeftMargin($this->bodyLeftMargin());
						$this->Ln(max($this->ila_height - $this->y, $this->line_height));
						$this->ila_height = 0;
					}
				}
				else
				{
					$this->SetLeftMargin($this->bodyLeftMargin());
				}
			}

			unset($GLOBALS[$elkimg], $this->image_data, $this->image_info);
		}
	}

	/**
	 * Sets image attributes either from the HTML tag or from what we can determine from the
	 * image data
	 *
	 * @param array $attr
	 */
	private function _setImageAttr(array &$attr): void
	{
		// Set the type based on what was loaded
		$attr['type'] = $this->_validImageTypes[(int) $this->image_info[2]];

		// If no specific width/height was on the image tag, check in the style
		if (isset($attr['style']) && (!isset($attr['width']) && !isset($attr['height'])))
		{
			// Extract the style width and height
			if (preg_match('~.*?width:(\d+)px.*?~', $attr['style'], $matches))
			{
				$attr['width'] = $matches[1];
			}
			if (preg_match('~.*?height:(\d+)px.*?~', $attr['style'], $matches))
			{
				$attr['height'] = $matches[1];
			}
		}

		// No size set that we can find, so use the image size
		if (empty($attr['width']) && empty($attr['height']))
		{
			$attr['width'] = $this->image_info[0];
			$attr['height'] = $this->image_info[1];
		}
		// Maybe a width but no height, square is good
		elseif (!empty($attr['width']) && empty($attr['height']))
		{
			$attr['height'] = $attr['width'];
		}
		// Maybe a height but no width, square is dandy
		elseif (empty($attr['width']) && !empty($attr['height']))
		{
			$attr['width'] = $attr['height'];
		}
	}

	/**
	 * Given an image URL load its data to memory
	 *
	 * @param string $name
	 * @return void '' if no path extension found
	 */
	private function _fetch_image(string $name): void
	{
		global $boardurl;

		require_once(SUBSDIR . '/Package.subs.php');

		$this->image_data = '';
		$this->image_info = [];

		// Local file or remote?
		$pathinfo = pathinfo($name);

		// Not going to look then
		if (!isset($pathinfo['extension']))
		{
			return;
		}

		// Add svg to the list of valid image types for local files for smiley support
		$validExtensions = array_merge($this->_validImageTypes, ['svg']);

		if ($pathinfo['extension'] === 'gal' ||
			(str_contains($name, $boardurl) && in_array($pathinfo['extension'], $validExtensions, true)))
		{
			// Gallery image?
			if ($pathinfo['extension'] === 'gal')
			{
				$name = substr($name, 0, -4);
			}

			// A path without a filename is used by some gallery images.
			$file = $pathinfo['filename'] !== '' ? str_replace($boardurl, BOARDDIR, $name) : $pathinfo['dirname'];
			$this->image_data = (string) @file_get_contents($file);
		}
		else
		{
			$this->image_data = fetch_web_data($name);
		}

		if (empty($this->image_data))
		{
			return;
		}

		// Handle SVG rasterization to PNG
		if (strtolower($pathinfo['extension']) === 'svg' || str_contains($this->image_data, '<svg'))
		{
			$this->_convertSvgToPng();
		}

		// Image size and type
		$this->image_info = @getimagesizefromstring($this->image_data);
	}

	/**
	 * Converts in-memory SVG image data to PNG format.
	 * Prefers rsvg-convert when available, otherwise falls back to Imagick.
	 * Transparency is flattened onto a white background so the PDF image
	 * parser does not have to handle an alpha channel.
	 */
	private function _convertSvgToPng(): void
	{
		if (empty($this->image_data))
		{
			return;
		}

		if ($this->_convertSvgWithRsvg())
		{
			return;
		}

		if (!ImageMagick::canUse())
		{
			return;
		}

		try
		{
			$im = new Imagick();
			$im->setBackgroundColor(new \ImagickPixel('white'));
			$im->readImageBlob($this->image_data);
			$im->setImageBackgroundColor(new \ImagickPixel('white'));
			$im->setImageAlphaChannel(Imagick::ALPHACHANNEL_REMOVE);
			$im->setImageDepth(8);
			$im->setImageType(Imagick::IMGTYPE_TRUECOLOR);
			$im->setImageFormat('png');

			$this->image_data = $im->getImageBlob();
			$im->clear();
		}
		catch (\Exception $e)
		{
			// Conversion failed, reset image_data so it falls back to a text link
			$this->image_data = '';
		}
	}

	/**
	 * Finds the rsvg-convert executable if it is available.
	 *
	 * @return string|null
	 */
	private function _findRsvgConvert(): ?string
	{
		static $path = false;

		if ($path !== false)
		{
			return $path;
		}

		$path = null;
		if (PHP_OS_FAMILY !== 'Windows' && function_exists('shell_exec'))
		{
			$found = @shell_exec('command -v rsvg-convert 2>/dev/null');
			if (is_string($found) && trim($found) !== '')
			{
				$path = trim($found);
			}
		}

		return $path;
	}

	/**
	 * Converts SVG data to PNG using rsvg-convert.
	 *
	 * @return bool
	 */
	private function _convertSvgWithRsvg(): bool
	{
		$rsvg = $this->_findRsvgConvert();
		if ($rsvg === null || empty($this->image_data))
		{
			return false;
		}

		$tmp = tempnam(sys_get_temp_dir(), 'elkpdf_');
		if ($tmp === false)
		{
			return false;
		}

		$svgFile = $tmp . '.svg';
		if (!@rename($tmp, $svgFile))
		{
			@unlink($tmp);

			return false;
		}

		if (@file_put_contents($svgFile, $this->image_data) === false)
		{
			@unlink($svgFile);

			return false;
		}

		$dimensions = $this->_getSvgDimensions();
		$sizeArgs = '';
		if ($dimensions[0] > 0 && $dimensions[1] > 0)
		{
			$sizeArgs = ' --width=' . (int) round($dimensions[0]) . ' --height=' . (int) round($dimensions[1]);
		}

		$command = 'timeout 10 ' . escapeshellarg($rsvg) . ' --format=png' . $sizeArgs . ' ' . escapeshellarg($svgFile) . ' 2>/dev/null';
		$png = @shell_exec($command);
		@unlink($svgFile);

		if (!is_string($png) || $png === '' || !str_starts_with($png, "\x89PNG\r\n\x1a\n"))
		{
			return false;
		}

		$png = $this->_flattenPngOnWhite($png);
		if ($png === '' || !str_starts_with($png, "\x89PNG\r\n\x1a\n"))
		{
			return false;
		}

		$this->image_data = $png;

		return true;
	}

	/**
	 * Determines the SVG viewBox or explicit pixel dimensions.
	 *
	 * @return array{0: float, 1: float}
	 */
	private function _getSvgDimensions(): array
	{
		if (!preg_match('/<svg\b[^>]*>/i', $this->image_data, $match))
		{
			return [0.0, 0.0];
		}

		$tag = $match[0];
		if (preg_match('/\bviewBox\s*=\s*(["\'])(.*?)\1/i', $tag, $viewBox))
		{
			$parts = preg_split('/[\s,]+/', trim($viewBox[2]));
			if (count($parts) >= 4 && is_numeric($parts[2]) && is_numeric($parts[3]))
			{
				return [(float) $parts[2], (float) $parts[3]];
			}
		}

		if (preg_match('/\bwidth\s*=\s*["\']\s*([\d.]+)/i', $tag, $width)
			&& preg_match('/\bheight\s*=\s*["\']\s*([\d.]+)/i', $tag, $height))
		{
			return [(float) $width[1], (float) $height[1]];
		}

		return [0.0, 0.0];
	}

	/**
	 * Flattens PNG image data onto a white background and ensures 8-bit output.
	 *
	 * @param string $data
	 * @return string
	 */
	private function _flattenPngOnWhite(string $data): string
	{
		if (ImageMagick::canUse())
		{
			try
			{
				$im = new Imagick();
				$im->readImageBlob($data);
				$im->setImageBackgroundColor(new \ImagickPixel('white'));
				$im->setImageAlphaChannel(Imagick::ALPHACHANNEL_REMOVE);
				$im->setImageDepth(8);
				$im->setImageType(Imagick::IMGTYPE_TRUECOLOR);
				$im->setImageFormat('png');
				$png = $im->getImageBlob();
				$im->clear();

				return $png;
			}
			catch (\Exception)
			{
				// Fall through to GD
			}
		}

		if (GD2::canUse())
		{
			$src = @imagecreatefromstring($data);
			if ($src !== false)
			{
				$width = imagesx($src);
				$height = imagesy($src);
				$img = imagecreatetruecolor($width, $height);
				$white = imagecolorallocate($img, 255, 255, 255);
				imagefilledrectangle($img, 0, 0, $width - 1, $height - 1, $white);
				imagealphablending($img, true);
				imagecopy($img, $src, 0, 0, 0, 0, $width, $height);
				imageinterlace($img, 0);
				ob_start();
				$success = imagepng($img);
				$png = (string) ob_get_clean();
				imagedestroy($src);
				imagedestroy($img);

				return $success ? $png : '';
			}
		}

		return $data;
	}

	/**
	 * Determine the scale for an image to fit in the page limits
	 * Returns the image width height in page units not px
	 *
	 * @param int $width in px
	 * @param int $height in px
	 *
	 * @return array (width, height)
	 */
	private function _scale_image(int $width, int $height, bool $isSmiley = false): array
	{
		if ($isSmiley)
		{
			// Target height matches line height (typically ~4.0 - 4.5 mm)
			$thumbHeight = min((float) $this->line_height, 4.2);

			// Maintain aspect ratio
			$aspectRatio = ($height > 0) ? ($width / $height) : 1.0;
			$thumbWidth = $thumbHeight * $aspectRatio;

			return [$thumbWidth, $thumbHeight];
		}

		// Normalize to page units
		$width = (int) $this->_px2mm($width);
		$height = (int) $this->_px2mm($height);
		$across = 2;
		$down = 3;

		// Max width and height
		$max_width = floor($this->page_width / $across - ($across - 1) * 2);
		$max_height = floor($this->page_height / $down - ($down - 1) * 2);

		// Some scaling may be needed, does the image even fit on a page?
		if ($max_width < $width && $width >= $height)
		{
			$thumbWidth = $max_width;
			$thumbHeight = ($max_width / $width) * $height;
		}
		elseif ($max_height < $height && $height >= $width)
		{
			$thumbHeight = $max_height;
			$thumbWidth = ($max_height / $height) * $width;
		}
		else
		{
			$thumbHeight = $height;
			$thumbWidth = $width;
		}

		return [floor($thumbWidth), floor($thumbHeight)];
	}

	/**
	 * Add the poll question, options and vote count
	 */
	public function add_poll($name, $options, $allowed_view_votes): void
	{
		global $txt;

		// The question
		$this->Ln(2);
		$this->SetFont($this->font_face, '', $this->font_size);
		$this->Write($this->line_height, $txt['poll_question'] . ': ');
		$this->SetFont($this->font_face, 'B', $this->font_size);
		$this->Write($this->line_height, $name);
		$this->SetFont($this->font_face, '', $this->font_size);
		$this->Ln($this->line_height);

		// Choices with vote count
		$print_options = 1;
		foreach ($options as $option)
		{
			$this->SetFont($this->font_face, '', $this->font_size);
			$this->Write($this->line_height, $txt['option'] . ' ' . $print_options++ . ' » ');
			$this->SetFont($this->font_face, 'B', $this->font_size);
			$this->Write($this->line_height, $option['option']);
			$this->SetFont($this->font_face, '', $this->font_size);

			if ($allowed_view_votes)
			{
				$this->Write($this->line_height, ' (' . $txt['votes'] . ': ' . $option['votes'] . ')');
			}

			$this->Ln($this->line_height);
		}

		// Close and move on
		$this->_draw_line();
		$this->Ln($this->line_height);
	}

	/**
	 * Output the header above each post-body
	 *
	 * @param string $subject
	 * @param string $author
	 * @param string $date
	 */
	public function message_header(string $subject, string $author, string $date): void
	{
		global $txt;

		$this->SetLeftMargin($this->default_lMargin);

		// Make sure the head stays with the body
		if ($this->y + 4 > $this->page_height)
		{
			$this->AddPage();
			$this->ila_height = 0;
		}

		// Subject
		$this->_draw_line();
		$this->SetFont($this->font_face, '', $this->font_size - 1);
		$this->Write($this->line_height, $txt['title'] . ': ');
		$this->SetFont($this->font_face, 'B', $this->font_size - 1);
		$this->Write($this->line_height, $subject);
		$this->Ln(4);

		// Posted by and time
		$this->SetFont($this->font_face, '', $this->font_size - 1);
		$this->Write($this->line_height, $txt['post_by'] . ': ');
		$this->SetFont($this->font_face, 'B', $this->font_size - 1);
		$this->Write($this->line_height, $author . ' ');
		$this->SetFont($this->font_face, '', $this->font_size - 1);
		$this->Write($this->line_height, $txt['search_on'] . ' ');
		$this->SetFont($this->font_face, 'B', $this->font_size - 1);
		$this->Write($this->line_height, $date);

		$this->Ln($this->line_height);
		$this->_draw_line();
		$this->Ln(2);
	}

	/**
	 * Items to print below the end of the message to provide separation
	 */
	public function end_message(): void
	{
		$this->Ln(!empty($this->ila_height) ? max($this->ila_height - $this->y, $this->line_height) : 10);
		$this->ila_height = 0;
	}

	/**
	 * Print a page header, called automatically by fPDF
	 */
	public function Header(): void
	{
		global $context, $txt;

		$linktree = $context['category_name'] . ' » ' . (!empty($context['parent_boards']) ? implode(' » ', $context['parent_boards']) . ' » ' : '') . $context['board_name'] . ' » ' . $txt['topic_started'] . ': ' . $context['poster_name'] . ' ' . $txt['search_on'] . ' ' . $context['post_time'];

		// Reset ILA state on every page (covers auto page-breaks where begin_page() is not called)
		$this->ila_height = 0;
		$this->SetLeftMargin($this->default_lMargin);
		$this->SetFont($this->font_face, '', $this->font_size);
		$this->_elk_set_text_color(0, 0, 0);
		$this->SetFillColor(0, 0, 0);
		$this->Write($this->line_height, $linktree);
		$this->Ln($this->line_height);
		$this->_draw_rectangle();
		$this->Ln($this->line_height);

		$this->pageBodyTop = $this->y;

		// If the quote block wrapped pages, reset the values to the page top
		if ($this->in_quote > 0)
		{
			$this->quote_start_y = $this->y + self::CALLOUT_PADDING * $this->quoteCalloutDepth;
			$this->_elk_set_text_color(100, 100, 45);
		}

		foreach (array_keys($this->callouts) as $depth)
		{
			$this->callouts[$depth]['top'] = $this->y + self::CALLOUT_PADDING * $depth;
		}
		$this->SetLeftMargin($this->bodyLeftMargin());
		$this->Ln(self::CALLOUT_PADDING * count($this->callouts));
	}

	/**
	 * Output a page footer, called automatically by fPDF
	 */
	public function Footer()
	{
		global $scripturl, $topic, $mbname, $txt, $context;

		if ($this->in_quote > 0)
		{
			$this->drawQuoteBox($this->PageBreakTrigger);
		}
		foreach ($this->callouts as $callout)
		{
			$this->drawCalloutBox($callout, $this->PageBreakTrigger);
		}

		$this->SetLeftMargin($this->default_lMargin);
		$this->SetFont($this->font_face, '', $this->font_size - 1);
		$this->SetY($this->h - 6);
		$this->_draw_line();
		$this->Write($this->line_height, $txt['page'] . ' ' . $this->page . ' / {elk_nb} ---- ' . html_entity_decode(un_htmlspecialchars($mbname)) . ' ---- ' . $txt['topic'] . ' ' . $txt['link'] . ': ');
		$this->_add_link($scripturl . '?topic=' . $topic, un_htmlspecialchars($context['topic_subject']));
	}

	/**
	 * Set the text color to an r,g,b value
	 *
	 * @param int $r
	 * @param int $g
	 * @param int $b
	 */
	private function _elk_set_text_color(int $r, int $g = 0, int $b = 0): void
	{
		static $_r = 0, $_g = 0, $_b = 0;

		// Repeat the current color
		if ($r === -1)
		{
			$this->SetTextColor($_r, $_g, $_b);
		}
		// Or set a new one
		else
		{
			$this->SetTextColor($r, $g, $b);
			$_r = $r;
			$_g = $g;
			$_b = $b;
		}
	}

	/**
	 * Tracks nested emphasis independently of the font selected for code blocks.
	 */
	private function _set_style(string $tag, bool $enable): void
	{
		$this->styleDepth[$tag] = max(0, $this->styleDepth[$tag] + ($enable ? 1 : -1));
		if ($this->FontFamily !== self::MONOSPACE_FONT)
		{
			$this->SetFont('', $this->inlineStyle());
		}
	}

	/**
	 * Load the monospace font for code blocks and inline code.
	 */
	private function loadMonospaceFont(): void
	{
		$this->AddFont(self::MONOSPACE_FONT, '', 'DejaVuSansMono.ttf', true);
	}

	/**
	 * Returns the current inline style based on the style depth.
	 *
	 * @return string The current inline style.
	 */
	private function inlineStyle(): string
	{
		return implode('', array_keys(array_filter($this->styleDepth)));
	}

	/**
	 * Conversion pixel -> millimeter at 96 dpi
	 *
	 * @param int $px
	 * @return float
	 */
	private function _px2mm(int $px): float
	{
		return ($px * 25.4) / 96;
	}

	/**
	 * Conversion millimeter -> pixel at 96 dpi
	 *
	 * @param int $mm
	 * @return float
	 */
	private function _mm2px(int $mm): float
	{
		return ($mm * 96) / 25.4;
	}

	/**
	 * Draw a horizontal line
	 */
	private function _draw_line(): void
	{
		$this->Line($this->lMargin, $this->y, ($this->w - $this->rMargin), $this->y);
	}

	/**
	 * Draw a filled rectangle
	 */
	private function _draw_rectangle(): void
	{
		$this->Rect($this->lMargin, $this->y, (int) ($this->w - $this->lMargin - $this->lMargin), 1, 'F');
	}

	/**
	 * Returns the available page width for printing
	 */
	private function _get_page_width(): void
	{
		$this->page_width = (int) round($this->w - $this->rMargin - $this->lMargin, 0);
	}

	/**
	 * Returns the available page height for printing
	 */
	private function _get_page_height(): void
	{
		$this->page_height = (int) round($this->h - $this->bMargin - $this->tMargin, 0);
	}
}
