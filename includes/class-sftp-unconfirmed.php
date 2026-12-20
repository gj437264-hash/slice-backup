<?php
/**
 * Thrown when a test meets an SFTP server whose host key the admin has not confirmed yet.
 *
 * It carries the fingerprint so the screen can show it. Nothing has been sent to the server when
 * this is thrown: the host key is read before any password or key is offered.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * An SFTP host key that still has to be confirmed.
 */
final class SftpUnconfirmed extends \RuntimeException {
    /** @var string SHA256 fingerprint in OpenSSH format. */
    public $fingerprint;

    public function __construct(string $fingerprint) {
        parent::__construct('SFTP host key not confirmed yet.');
        $this->fingerprint = $fingerprint;
    }
}