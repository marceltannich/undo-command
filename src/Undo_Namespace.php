<?php
/**
 * The undo command namespace.
 *
 * @package Tannich\Undo_Command
 */

namespace Tannich\Undo_Command;

use WP_CLI\Dispatcher\CommandNamespace;

// WP-CLI prints every untagged line of the class docblock in `wp help undo`, so
// the docblock holds only the user-facing summary. It must stay true until
// recording and the subcommands exist.

/**
 * Undoes WP-CLI commands. This version records nothing and cannot undo anything yet.
 *
 * @since 1.0.0
 */
class Undo_Namespace extends CommandNamespace {
}
