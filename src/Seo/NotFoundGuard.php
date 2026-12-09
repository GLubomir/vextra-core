<?php
/**
 * Unknown URLs answer 404 (TASK-079).
 *
 * WordPress core guesses a post from a mistyped / truncated slug (`redirect_guess_404_permalink`) and 301s to it: a soft duplicate of a random
 * product (the slug prefix of every long product name resolves). Turned off for the whole site; real moves are explicit Rank Math 301s
 * (reslug, merges, brand base), the 404 template / Rank Math 404 Monitor keep working.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Seo;

final class NotFoundGuard {

	public function register(): void {
		add_filter( 'do_redirect_guess_404_permalink', '__return_false' );
	}
}
