<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

/**
 * DirectAdmin could not be reached or refused a call. The message can be shown to the user as it is; it never
 * carries a key, a session or a private key.
 */
final class ApiException extends \SslPlugin\Panel\PanelException
{
}
