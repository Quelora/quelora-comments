/**
 * Restores the site after a run (tests/e2e/site/teardown.php).
 */
import { wp } from './lib/site.mjs';

export default function globalTeardown() {
	wp( [ 'eval-file', 'tests/e2e/site/teardown.php' ] );
}
