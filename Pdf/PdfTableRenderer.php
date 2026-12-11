<?php

/**
 * @package "PDF" Addon for Elkarte
 * @license BSD http://opensource.org/licenses/BSD-3-Clause
 */

namespace Addons\Pdf;

use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;

/**
 * Lays out the forum's basic HTML tables in PdfGenerator.
 */
trait PdfTableRenderer
{
	private const TABLE_PADDING = 1.5;
	private const TABLE_COLUMN_MINIMUM = 12.0;

	/** @return array<string, DOMElement> */
	private function extractTables(): array
	{
		$tables = [];
		$xpath = new DOMXPath($this->doc);
		foreach ($xpath->query('//table[not(ancestor::table)]') as $table)
		{
			$id = bin2hex(random_bytes(8));
			$placeholder = $this->doc->createElement('pdf-table');
			$placeholder->setAttribute('id', $id);
			$parent = $table->parentNode;

			// The forum adds this wrapper for browser scrolling.
			$target = $parent instanceof DOMElement && $parent->tagName === 'div'
				&& $parent->getAttribute('class') === 'bbc_table_container'
				&& $parent->childElementCount === 1 && trim($parent->textContent) === trim($table->textContent)
				? $parent : $table;

			$tables[$id] = $table->cloneNode(true);
			$target->parentNode->replaceChild($placeholder, $target);
		}

		return $tables;
	}

	private function renderTable(DOMElement $table): void
	{
		$family = $this->FontFamily;
		$style = $this->getTextStyle();
		$color = $this->TextColor;
		$xpath = new DOMXPath($this->doc);
		$rows = [];
		$columnCount = 0;
		foreach ($xpath->query('./tr | ./thead/tr | ./tbody/tr | ./tfoot/tr', $table) as $row)
		{
			$cells = [];
			foreach ($xpath->query('./th | ./td', $row) as $cell)
			{
				$header = $cell->tagName === 'th';
				$items = $this->tableCellItems($this->tableCellContent($cell, $family, $style . ($header ? 'B' : '')));
				$natural = max(array_column($this->layoutTableCell($items, INF), 'width'));
				$cells[] = ['header' => $header, 'items' => $items, 'width' => $natural + 2 * self::TABLE_PADDING];
			}

			if ($cells !== [])
			{
				$rows[] = $cells;
				$columnCount = max($columnCount, count($cells));
			}
		}

		if ($rows === [])
		{
			return;
		}

		$left = $this->lMargin;
		if ($this->ila_height > $this->y)
		{
			$this->Ln(max($this->line_height, $this->ila_height - $this->y));
			$left = $this->bodyLeftMargin();
			$this->SetLeftMargin($left);
		}
		elseif ($this->x > $left)
		{
			$this->Ln($this->line_height);
		}
		$this->ila_height = 0;
		$this->_first_node = false;

		$available = $this->w - $this->rMargin - $left;
		$widths = $this->tableColumnWidths($rows, $columnCount, $available);
		$stacked = $widths === [];
		if ($stacked)
		{
			$widths = [$available];
		}

		$layout = [];
		$headerCount = 0;
		foreach ($rows as $row)
		{
			$isHeader = !$stacked && count($row) === $columnCount && !in_array(false, array_column($row, 'header'), true);
			if ($isHeader && $headerCount === count($layout))
			{
				$headerCount++;
			}

			foreach ($stacked ? array_chunk($row, 1) : [$row] as $cells)
			{
				$lines = [];
				foreach ($widths as $index => $width)
				{
					$lines[] = $this->layoutTableCell($cells[$index]['items'] ?? [], $width - 2 * self::TABLE_PADDING);
				}
				$layout[] = ['cells' => $lines, 'height' => max(array_map('count', $lines))];
			}
		}

		$this->drawTable($layout, $widths, $left, $headerCount, $color);
		$this->SetFont($family, $style);
		$this->TextColor = $color;
		$this->ColorFlag = $color !== $this->FillColor;
		$this->SetX($left);
	}

	/**
	 * Collect styled text, explicit breaks and images in document order.
	 *
	 * @return \Generator<int, array>
	 */
	private function tableCellContent(DOMNode $parent, string $family, string $style, string $link = ''): \Generator
	{
		foreach ($parent->childNodes as $node)
		{
			if ($node instanceof DOMText)
			{
				yield ['text' => $node->nodeValue, 'family' => $family, 'style' => $style, 'link' => $link];
				continue;
			}

			if (!$node instanceof DOMElement)
			{
				continue;
			}

			$tag = $node->tagName;
			if ($tag === 'br')
			{
				yield ['break' => true];
			}
			elseif ($tag === 'img')
			{
				yield $this->tableImage($node, $style, $link) + ['family' => $family];
			}
			else
			{
				$block = in_array($tag, ['div', 'p', 'li', 'blockquote', 'pre', 'table', 'td', 'th'], true);
				if ($block)
				{
					yield ['block' => true];
				}

				$emphasis = match ($tag)
				{
					'b', 'strong', 'th' => 'B',
					'i', 'em' => 'I',
					'u' => 'U',
					'del', 's', 'strike' => 'S',
					default => '',
				};
				$runFamily = $family;
				if ($tag === 'span' && in_array('bbc_code_inline', preg_split('/\s+/', $node->getAttribute('class')), true))
				{
					$this->loadMonospaceFont();
					$runFamily = self::MONOSPACE_FONT;
				}
				yield from $this->tableCellContent($node, $runFamily, $style . $emphasis, $tag === 'a' ? $node->getAttribute('href') : $link);

				if ($block)
				{
					yield ['block' => true];
				}
			}
		}
	}

	private function tableImage(DOMElement $node, string $style, string $link): array
	{
		$src = $node->getAttribute('src');
		$caption = $node->getAttribute('alt') ?: $node->getAttribute('title');
		$isSmiley = $this->isSmiley($src, $node->getAttribute('class'));
		if ($isSmiley)
		{
			$this->_fetch_image($src);
			if (isset($this->_validImageTypes[$this->image_info[2] ?? 0]))
			{
				$attr = [];
				foreach ($node->attributes as $attribute)
				{
					$attr[$attribute->name] = $attribute->value;
				}

				$this->_setImageAttr($attr);
				[$width, $height] = $this->_scale_image((int) $attr['width'] ?: $this->image_info[0],
					(int) $attr['height'] ?: $this->image_info[1], true);
				return [
					'image' => $this->image_data,
					'key' => 'img' . md5($this->image_data),
					'type' => $attr['type'],
					'width' => $width,
					'height' => $height,
					'link' => $link,
				];
			}
		}

		$caption = $caption ?: basename(parse_url($src, PHP_URL_PATH) ?: '');
		return ['text' => $caption ?: $src, 'style' => $style, 'link' => $link ?: ($isSmiley ? '' : $src)];
	}

	/**
	 * Keep adjacent styled fragments in one word for wrapping.
	 */
	private function tableCellItems(iterable $content): array
	{
		$items = [];
		$word = [];
		foreach ($content as $part)
		{
			if (isset($part['text']))
			{
				$monospace = $part['family'] === self::MONOSPACE_FONT;
				$part['style'] = (!$monospace && str_contains($part['style'], 'B') ? 'B' : '')
					. (!$monospace && str_contains($part['style'], 'I') ? 'I' : '')
					. ($part['link'] !== '' || str_contains($part['style'], 'U') ? 'U' : '')
					. (str_contains($part['style'], 'S') ? 'S' : '');
				foreach (preg_split('/([ \t\r\n\f]+)/', $part['text'], -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $text)
				{
					$run = $part;
					$run['text'] = trim($text) === '' ? ' ' : $text;
					$run['width'] = $this->tableTextWidth($run);

					if ($run['text'] === ' ')
					{
						if ($word !== [])
						{
							$items[] = ['word' => $word, 'width' => array_sum(array_column($word, 'width'))];
							$word = [];
						}

						$items[] = ['space' => $run];
					}
					else
					{
						$word[] = $run;
					}
				}

				continue;
			}

			if ($word !== [])
			{
				$items[] = ['word' => $word, 'width' => array_sum(array_column($word, 'width'))];
				$word = [];
			}
			$items[] = $part;
		}

		if ($word !== [])
		{
			$items[] = ['word' => $word, 'width' => array_sum(array_column($word, 'width'))];
		}

		return $items;
	}

	private function tableTextWidth(array $run): float
	{
		$this->SetFont($run['family'], $run['style']);
		return $this->GetStringWidth($run['text']);
	}

	private function tableColumnWidths(array $rows, int $count, float $available): array
	{
		$preferred = array_fill(0, $count, self::TABLE_COLUMN_MINIMUM);
		foreach ($rows as $row)
		{
			foreach ($row as $index => $cell)
			{
				$preferred[$index] = max($preferred[$index], $cell['width']);
			}
		}

		$total = array_sum($preferred);
		if ($total <= $available)
		{
			return $preferred;
		}

		$minimum = $count * self::TABLE_COLUMN_MINIMUM;
		if ($minimum > $available)
		{
			return [];
		}

		// Shrink only the portion above the minimum readable width.
		$ratio = ($available - $minimum) / ($total - $minimum);
		return array_map(static fn ($width) => self::TABLE_COLUMN_MINIMUM + ($width - self::TABLE_COLUMN_MINIMUM) * $ratio, $preferred);
	}

	/** @return list<array{runs: array, width: float}> */
	private function layoutTableCell(array $items, float $limit): array
	{
		// Allow for rounding when padding is subtracted from the measured column width.
		$limit += 0.000001;
		$lines = [];
		$line = ['runs' => [], 'width' => 0.0];
		$space = null;
		$previousImage = false;
		$blockBreak = false;
		foreach ($items as $item)
		{
			if (isset($item['space']))
			{
				$space ??= $item['space'];
				continue;
			}
			if (isset($item['block']))
			{
				$blockBreak = true;
				continue;
			}

			$image = isset($item['image']);
			if ($image && $item['width'] > $limit)
			{
				$item['height'] *= $limit / $item['width'];
				$item['width'] = $limit;
			}
			$gap = max($space['width'] ?? 0, self::INLINE_IMAGE_GAP * ((int) $previousImage + (int) $image));
			$explicitBreak = isset($item['break']);
			if ($explicitBreak || ($line['runs'] !== [] && ($blockBreak || $line['width'] + $gap + $item['width'] > $limit)))
			{
				$lines[] = $line;
				$line = ['runs' => [], 'width' => 0.0];
			}

			if (!$explicitBreak)
			{
				if ($line['runs'] !== [])
				{
					if (!$previousImage && !$image && $space !== null)
					{
						$this->appendTableRun($line, $space);
					}
					else
					{
						$line['width'] += $gap;
					}
				}

				if ($item['width'] <= $limit)
				{
					foreach ($image ? [$item] : $item['word'] as $run)
					{
						$this->appendTableRun($line, $run);
					}
				}
				else
				{
					$this->wrapTableWord($item['word'], $limit, $lines, $line);
				}
			}

			$space = null;
			$previousImage = $image;
			$blockBreak = false;
		}

		$lines[] = $line;
		return $lines;
	}

	private function wrapTableWord(array $word, float $limit, array &$lines, array &$line): void
	{
		foreach ($word as $run)
		{
			preg_match_all('/\X/u', $run['text'], $matches);
			foreach ($matches[0] as $character)
			{
				$part = $run;
				$part['text'] = $character;
				$part['width'] = $this->tableTextWidth($part);
				if ($line['runs'] !== [] && $line['width'] + $part['width'] > $limit)
				{
					$lines[] = $line;
					$line = ['runs' => [], 'width' => 0.0];
				}
				$this->appendTableRun($line, $part);
			}
		}
	}

	private function appendTableRun(array &$line, array $run): void
	{
		$last = array_key_last($line['runs']);
		$run['offset'] = $line['width'];
		$line['width'] += $run['width'];
		if (isset($run['text'], $line['runs'][$last]['text'])
			&& $line['runs'][$last]['family'] === $run['family']
			&& $line['runs'][$last]['style'] === $run['style'] && $line['runs'][$last]['link'] === $run['link'])
		{
			$line['runs'][$last]['text'] .= $run['text'];
			$line['runs'][$last]['width'] += $run['width'];
		}
		else
		{
			$line['runs'][] = $run;
		}
	}

	private function drawTable(array $rows, array $widths, float $left, int $headerCount, string $color): void
	{
		$padding = 2 * self::TABLE_PADDING;
		$freshRoom = $this->PageBreakTrigger - $this->pageBodyTop;
		$headers = $headerCount < count($rows) ? array_slice($rows, 0, $headerCount) : [];
		$headerHeight = array_sum(array_column($headers, 'height')) * $this->line_height + count($headers) * $padding;

		if ($headers !== [] && $headerHeight + $padding + $this->line_height <= $freshRoom)
		{
			$firstBodyHeight = $rows[$headerCount]['height'] * $this->line_height + $padding;
			$keep = $headerHeight + ($headerHeight + $firstBodyHeight <= $freshRoom ? $firstBodyHeight : $padding + $this->line_height);
			if ($this->y + $keep > $this->PageBreakTrigger)
			{
				$this->tablePageBreak($left);
			}
		}
		else
		{
			$headers = [];
			$headerHeight = 0;
		}

		foreach ($rows as $index => $row)
		{
			$repeat = $index >= $headerCount ? $headers : [];
			$freshRowRoom = $freshRoom - ($repeat === [] ? 0 : $headerHeight);
			$offset = 0;
			while ($offset < $row['height'])
			{
				$remaining = $row['height'] - $offset;
				$available = $this->PageBreakTrigger - $this->y;
				$rowHeight = $remaining * $this->line_height + $padding;
				if ($available < $this->line_height + $padding
					|| ($offset === 0 && $rowHeight > $available && $rowHeight <= $freshRowRoom))
				{
					$this->tablePageBreak($left);
					foreach ($repeat as $header)
					{
						$this->drawTableRow($header['cells'], $widths, $left, 0, $header['height'], $color);
					}
				}

				$lines = (int) floor(($this->PageBreakTrigger - $this->y - $padding) / $this->line_height);
				$count = min($remaining, max(1, $lines));
				$this->drawTableRow($row['cells'], $widths, $left, $offset, $count, $color);
				$offset += $count;
			}
		}
	}

	private function tablePageBreak(float $left): void
	{
		$this->AddPage($this->CurOrientation, $this->CurPageSize, $this->CurRotation);
		$this->SetLeftMargin($left);
	}

	private function drawTableRow(array $cells, array $widths, float $x, int $offset, int $count, string $color): void
	{
		$y = $this->y;
		$height = $count * $this->line_height + 2 * self::TABLE_PADDING;
		foreach ($cells as $column => $lines)
		{
			$this->Rect($x, $y, $widths[$column], $height);
			foreach (array_slice($lines, $offset, $count) as $index => $line)
			{
				$top = $y + self::TABLE_PADDING + $index * $this->line_height;
				foreach ($line['runs'] as $run)
				{
					$this->drawTableRun($run, $x + self::TABLE_PADDING + $run['offset'], $top, $color);
				}
			}

			$x += $widths[$column];
		}
		$this->SetY($y + $height);
	}

	private function drawTableRun(array $run, float $x, float $top, string $color): void
	{
		if (isset($run['image']))
		{
			$GLOBALS[$run['key']] = $run['image'];
			$this->Image('elkimg://' . $run['key'], $x, $top + ($this->line_height - $run['height']) / 2,
				$run['width'], $run['height'], $run['type'], $run['link']);
			unset($GLOBALS[$run['key']]);
			return;
		}

		$this->SetFont($run['family'], $run['style']);
		$this->TextColor = $color;
		$this->ColorFlag = $color !== $this->FillColor;
		if ($run['link'] !== '')
		{
			$this->SetTextColor(0, 0, 255);
			$this->Link($x, $top + ($this->line_height - $this->FontSize) / 2, $run['width'], $this->FontSize, $run['link']);
		}

		$this->Text($x, $top + $this->line_height / 2 + .3 * $this->FontSize, $run['text']);
	}
}
