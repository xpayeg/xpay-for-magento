<?php

declare(strict_types=1);

namespace XPayEG\Payment\Model;

use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Encryption\EncryptorInterface;

/**
 * The only writer for the module's three credential paths (credentials are written by code, never
 * through a settings form). The config writer bypasses a field's own backend model,
 * so this class encrypts each value itself before writing; a save through
 * {@see \Magento\Framework\App\Config\Storage\Writer} is a select-then-insert-or-update, never an
 * atomic upsert, and every call here is a whole-value replace of one of only three paths.
 *
 * Every save reinitializes the configuration afterwards: within one request, a plain cache clean
 * is not enough to make a fresh read see what was just written, so nothing may skip this step.
 */
class CredentialWriter
{
    private const PATHS = [
        Config::XML_PATH_RESTRICTED_KEY,
        Config::XML_PATH_PUBLISHABLE_KEY,
        Config::XML_PATH_WEBHOOK_SECRET,
    ];

    private WriterInterface $writer;

    private EncryptorInterface $encryptor;

    private ReinitableConfigInterface $reinitableConfig;

    public function __construct(
        WriterInterface $writer,
        EncryptorInterface $encryptor,
        ReinitableConfigInterface $reinitableConfig
    ) {
        $this->writer = $writer;
        $this->encryptor = $encryptor;
        $this->reinitableConfig = $reinitableConfig;
    }

    /**
     * Encrypts and writes any subset of the three credential paths, at default scope, then
     * reinitializes the configuration so this same request's next read sees the new values.
     *
     * @param array<string,string> $keys Config path (one of this class's own PATHS) to plain
     *                                   value.
     */
    public function save(array $keys): void
    {
        $wrote = false;
        foreach ($keys as $path => $value) {
            if (!in_array($path, self::PATHS, true)) {
                continue;
            }
            $this->writer->save($path, $this->encryptor->encrypt($value));
            $wrote = true;
        }
        if ($wrote) {
            $this->reinitableConfig->reinit();
        }
    }

    /**
     * Deletes the webhook signing secret alone and reinitializes the configuration, for an
     * endpoint that is retired; the keys are the caller's to keep or clear.
     */
    public function clearWebhookSecret(): void
    {
        $this->writer->delete(Config::XML_PATH_WEBHOOK_SECRET);
        $this->reinitableConfig->reinit();
    }

    /**
     * Deletes all three credential paths and reinitializes the configuration.
     */
    public function clear(): void
    {
        foreach (self::PATHS as $path) {
            $this->writer->delete($path);
        }
        $this->reinitableConfig->reinit();
    }
}
