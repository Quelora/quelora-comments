/**
 * A link to a route of the admin page: a real `<a href>`, so it can be opened in a new tab, that a plain click
 * follows without reloading the page. Rendered as a tab (`role="tab"`, the app's tab bar), Space follows it too, as
 * the WAI-ARIA tabs pattern has it; Enter follows any link.
 *
 * SPDX-License-Identifier: MIT
 */
import { forwardRef } from 'react';
import { isPlainClick, navigate, routeUrl } from './navigate';

/**
 * @param {Object}                      props
 * @param {Object}                      props.to          The route's parameters (`{ tab: 'posts' }`).
 * @param {Object}                      props.children    The link's content.
 * @param {(event: MouseEvent) => void} [props.onClick]   Called first; it may prevent the navigation.
 * @param {(event: Event) => void}      [props.onKeyDown] Called first; it may prevent the navigation.
 * @param {Object}                      ref               Forwarded to the anchor (MUI's `component` prop needs it).
 * @return {Element} The link.
 */
function AdminLink( { to, children, onClick, onKeyDown, ...props }, ref ) {
	const handleClick = ( event ) => {
		onClick?.( event );
		if ( isPlainClick( event ) && ! props.target ) {
			event.preventDefault();
			navigate( to );
		}
	};

	const handleKeyDown = ( event ) => {
		onKeyDown?.( event );
		if (
			props.role === 'tab' &&
			event.key === ' ' &&
			! event.defaultPrevented
		) {
			event.preventDefault();
			navigate( to );
		}
	};

	return (
		<a
			{ ...props }
			ref={ ref }
			href={ routeUrl( to ).toString() }
			onClick={ handleClick }
			onKeyDown={ handleKeyDown }
		>
			{ children }
		</a>
	);
}

export default forwardRef( AdminLink );
