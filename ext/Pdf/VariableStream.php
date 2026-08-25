<?php

/**
 * @package "PDF" Addon for Elkarte
 * @author Spuds
 * @copyright (c) 2011-2025 Spuds
 * @license BSD http://opensource.org/licenses/BSD-3-Clause
 *
 * @version 2.0.0
 *
 */

namespace ElkArte\ext\Pdf;

/**
 * Basic stream functions for use in custom stream_wrapper_register.
 *
 * Uses a global variable as the stream. e.g. elkpdf://varname in global space
 */
class VariableStream
{
	protected int $position;
	protected string $varname;
	public $context;

	/**
	 * Callback for fopen()
	 *
	 * @param string $path
	 *
	 * @return boolean
	 */
	public function stream_open(string $path): bool
	{
		$url = parse_url($path);
		$this->varname = $url["host"];
		$this->position = 0;

		return true;
	}

	/**
	 * Callback for fread()
	 *
	 * @param int $count
	 * @return string
	 */
	public function stream_read(int $count): string
	{
		if (!isset($GLOBALS[$this->varname]))
		{
			return '';
		}

		$ret = substr($GLOBALS[$this->varname], $this->position, $count);
		$this->position += strlen($ret);

		return $ret;
	}

	/**
	 * Callback for fwrite()
	 *
	 * @param string $data
	 * @return int
	 */
	public function stream_write(string $data): int
	{
		if (!isset($GLOBALS[$this->varname]))
		{
			$GLOBALS[$this->varname] = $data;
		}
		else
		{
			$GLOBALS[$this->varname] = substr_replace($GLOBALS[$this->varname], $data, $this->position, strlen($data));
		}

		$this->position += strlen($data);

		return strlen($data);
	}

	/**
	 * Callback for ftell()
	 * @return int
     */
	public function stream_tell(): int
	{
		return $this->position;
	}

	/**
	 * Callback for feof()
	 */
	public function stream_eof(): bool
	{
		return !isset($GLOBALS[$this->varname]) || $this->position >= strlen($GLOBALS[$this->varname]);
	}

	/**
	 * Callback for fseek()
	 *
	 * @param int $offset
	 * @param int $whence
	 *
	 * @return boolean
	 */
	public function stream_seek(int $offset, int $whence): bool
	{
		$result = true;

		switch ($whence)
		{
			case SEEK_SET:
				if ($offset >= 0 && $offset < strlen($GLOBALS[$this->varname]))
				{
					$this->position = $offset;
				}
				else
				{
					$result = false;
				}
				break;
			case SEEK_CUR:
				if ($offset >= 0)
				{
					$this->position += $offset;
				}
				else
				{
					$result = false;
				}
				break;
			case SEEK_END:
				if (strlen($GLOBALS[$this->varname]) + $offset >= 0)
				{
					$this->position = strlen($GLOBALS[$this->varname]) + $offset;
				}
				else
				{
					$result = false;
				}
				break;
			default:
				$result = false;
		}

		return $result;
	}

	/**
	 * Callback for fstat().
	 *
	 * @return array
	 */
	public function stream_stat(): array
	{
		return [];
	}
}
