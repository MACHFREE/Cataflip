<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 *
 * Single-use, short-lived tokens that let a headless browser (server-side PDF
 * generation) open public/print_catalog_1.php without a Dolibarr session.
 * The raw token is never stored, only its sha256 as the file name.
 */

class CataflipPdfToken
{
	const TTL = 600; // seconds

	/** @var string */
	protected $dir;

	/**
	 * @param string $upload_dir Cataflip module output dir ($conf->cataflip->multidir_output[$conf->entity])
	 */
	public function __construct($upload_dir)
	{
		$this->dir = rtrim($upload_dir, '/').'/temp';
		if (!is_dir($this->dir)) {
			dol_mkdir($this->dir);
		}
	}

	protected function file($token)
	{
		return $this->dir.'/pdftoken_'.hash('sha256', $token).'.json';
	}

	/**
	 * Create a token. Only call from an authenticated admin context.
	 *
	 * @param bool $show_prices Whether the PDF rendered with this token includes prices
	 * @return string|false Raw token, or false if it could not be stored
	 */
	public function create($show_prices)
	{
		$this->purgeExpired();
		$token = bin2hex(random_bytes(24));
		$payload = json_encode(array('expires' => time() + self::TTL, 'show_prices' => (bool) $show_prices));
		if (file_put_contents($this->file($token), $payload) === false) {
			return false;
		}
		return $token;
	}

	/**
	 * Validate and burn a token (single use).
	 *
	 * @param string $token Raw token from the URL
	 * @return array|false array('show_prices' => bool) when valid, false otherwise
	 */
	public function consume($token)
	{
		if (!preg_match('/^[a-f0-9]{48}$/', (string) $token)) {
			return false;
		}
		$file = $this->file($token);
		if (!is_file($file)) {
			return false;
		}
		$data = json_decode((string) file_get_contents($file), true);
		@unlink($file);
		if (!is_array($data) || empty($data['expires']) || $data['expires'] < time()) {
			return false;
		}
		return array('show_prices' => !empty($data['show_prices']));
	}

	protected function purgeExpired()
	{
		foreach ((array) glob($this->dir.'/pdftoken_*.json') as $f) {
			if (filemtime($f) < time() - self::TTL * 2) {
				@unlink($f);
			}
		}
	}
}
