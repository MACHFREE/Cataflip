<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    cataflip/class/CataflipCache.class.php
 * \ingroup cataflip
 * \brief   File-based cache for the rendered public catalog, so anonymous
 *          visitors don't each trigger a full DB + filesystem regeneration.
 *          Regeneration is guarded by a lock file to avoid a "cache stampede"
 *          when many visitors hit an expired/missing cache at once.
 */

/**
 * Class CataflipCache
 */
class CataflipCache
{
	/** @var string Directory where the cache and lock files live */
	protected $dir;

	/** @var int Entity id (one cache file per entity) */
	protected $entity;

	/** @var int Time to live in seconds before a fresh cache is considered stale */
	protected $ttl;

	/** @var int Max seconds a request waits for another process to finish building the very first cache */
	protected $maxwait = 5;

	/** @var string Suffix distinguishing cache variants of the same entity (e.g. priced vs unpriced) */
	protected $variant;

	/**
	 * Constructor
	 *
	 * @param string   $upload_dir Cataflip module output dir (e.g. $conf->cataflip->multidir_output[$conf->entity])
	 * @param int      $entity     Entity id
	 * @param int|null $ttl        Cache lifetime in seconds. Defaults to CATAFLIP_CACHE_TTL global (86400s = 24h).
	 * @param string   $variant    Optional suffix so different renderings of the same entity (e.g. with
	 *                             vs without prices) don't overwrite each other's cache file.
	 */
	public function __construct($upload_dir, $entity, $ttl = null, $variant = '')
	{
		$this->dir = rtrim($upload_dir, '/').'/cache';
		$this->entity = (int) $entity;
		$this->variant = preg_replace('/[^a-z0-9_]/', '', (string) $variant);

		if ($ttl !== null) {
			$this->ttl = (int) $ttl;
		} else {
			// Note: getDolGlobalString() in this Dolibarr version ignores its 2nd (default) argument,
			// so an unset conf value must be defaulted here explicitly rather than relying on it.
			$conf_ttl = (int) getDolGlobalString('CATAFLIP_CACHE_TTL');
			$this->ttl = $conf_ttl > 0 ? $conf_ttl : 86400; // 24h
		}

		if (!is_dir($this->dir)) {
			dol_mkdir($this->dir);
		}
	}

	/**
	 * @return string Path of the serialized cache file for this entity
	 */
	protected function cacheFile()
	{
		return $this->dir.'/catalogo_'.$this->entity.($this->variant !== '' ? '_'.$this->variant : '').'.cache';
	}

	/**
	 * @return string Path of the lock file used while (re)building the cache
	 */
	protected function lockFile()
	{
		return $this->dir.'/catalogo_'.$this->entity.($this->variant !== '' ? '_'.$this->variant : '').'.lock';
	}

	/**
	 * Read the cache file if present.
	 *
	 * @return array|null Cached data (with 'generated_at') or null if missing/corrupt
	 */
	public function read()
	{
		$file = $this->cacheFile();
		if (!is_file($file)) {
			return null;
		}

		$raw = @file_get_contents($file);
		if ($raw === false || $raw === '') {
			return null;
		}

		$data = @unserialize($raw);
		if (!is_array($data) || empty($data['generated_at'])) {
			return null;
		}

		return $data;
	}

	/**
	 * @param array|null $data Cached data as returned by read()
	 * @return bool True if present and younger than the configured TTL
	 */
	public function isFresh($data)
	{
		return ($data !== null) && ((time() - $data['generated_at']) < $this->ttl);
	}

	/**
	 * Write data to the cache file atomically (write to temp file + rename, so a reader
	 * never sees a half-written file).
	 *
	 * @param array $data Data to cache (arbitrary serializable array)
	 * @return void
	 */
	public function write($data)
	{
		$data['generated_at'] = time();

		$tmp = $this->cacheFile().'.tmp'.getmypid();
		file_put_contents($tmp, serialize($data));
		@rename($tmp, $this->cacheFile());
	}

	/**
	 * Delete the cache file so the next request rebuilds it. Called by the invalidation
	 * trigger and by the manual "Regenerate cache" admin action.
	 *
	 * @return void
	 */
	public function purge()
	{
		$file = $this->cacheFile();
		if (is_file($file)) {
			@unlink($file);
		}
	}

	/**
	 * Get cached data, rebuilding it via $builder() when missing or expired.
	 * Rebuild is guarded by a non-blocking lock:
	 *  - If this process gets the lock, it rebuilds and writes the new cache.
	 *  - If another process already holds the lock and a (stale) cache exists, that
	 *    stale cache is served immediately instead of blocking the visitor.
	 *  - If another process holds the lock and there is no cache at all yet (first ever
	 *    hit), this process waits briefly for it to finish; if it takes too long, it
	 *    falls back to rendering live without touching the cache.
	 *
	 * @param callable $builder Callable returning the array to cache
	 * @return array Cached (or freshly built) data
	 */
	public function getOrBuild($builder)
	{
		$cached = $this->read();
		if ($this->isFresh($cached)) {
			return $cached;
		}

		$fp = @fopen($this->lockFile(), 'c');
		if ($fp && flock($fp, LOCK_EX | LOCK_NB)) {
			try {
				// Another process may have just rebuilt it while we were waiting for the lock
				$cached = $this->read();
				if ($this->isFresh($cached)) {
					return $cached;
				}

				$fresh = $builder();
				$this->write($fresh);
				return $this->read();
			} finally {
				flock($fp, LOCK_UN);
				fclose($fp);
			}
		}

		// A rebuild is already in progress elsewhere: serve stale cache rather than block
		if ($cached !== null) {
			if ($fp) {
				fclose($fp);
			}
			return $cached;
		}

		// No cache exists yet and someone else is building the very first one: wait a bit
		if ($fp) {
			$waited = 0;
			while ($waited < $this->maxwait) {
				usleep(200000); // 0.2s
				$waited += 0.2;
				$cached = $this->read();
				if ($cached !== null) {
					fclose($fp);
					return $cached;
				}
			}
			fclose($fp);
		}

		// Last resort: render live without caching so the visitor is never blocked forever
		return $builder();
	}
}
