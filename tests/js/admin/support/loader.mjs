/**
 * Module resolution for running the admin app's sources under `node --test`.
 *
 * - The sources import as webpack resolves them, without extensions (`../platform/site`) and from folders
 *   (`../platform/http`); Node's ESM resolver needs the file, so `.js` and `/index.js` are tried.
 * - `react` resolves to react-hooks.mjs, a small hooks runtime: the hooks under test run without a DOM or a renderer.
 */
const REACT = new URL( './react-hooks.mjs', import.meta.url ).href;

/**
 * Node's resolve hook.
 *
 * @param {string}                                                  specifier   The import.
 * @param {Object}                                                  context     Resolution context.
 * @param {(specifier: string, context: Object) => Promise<Object>} nextResolve The next resolver.
 * @return {Promise<Object>} The resolution.
 */
export async function resolve( specifier, context, nextResolve ) {
	if ( specifier === 'react' ) {
		return { url: REACT, shortCircuit: true };
	}
	try {
		return await nextResolve( specifier, context );
	} catch ( error ) {
		const relative = /^\.{1,2}\//.test( specifier );
		if (
			relative &&
			[ 'ERR_MODULE_NOT_FOUND', 'ERR_UNSUPPORTED_DIR_IMPORT' ].includes(
				error.code
			)
		) {
			for ( const suffix of [ '.js', '/index.js' ] ) {
				try {
					return await nextResolve( specifier + suffix, context );
				} catch {
					// Try the next form.
				}
			}
		}
		throw error;
	}
}
