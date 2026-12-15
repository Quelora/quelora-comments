/**
 * A minimal React hooks runtime for unit tests of the admin app's hooks (loaded in place of `react` by loader.mjs).
 *
 * renderHook() runs a hook like a component that renders nothing: state lives in slots in call order, effects run
 * after each render when their dependencies change (cleanups first), and state updates are batched as in React 18:
 * the updates of one task render once, in a microtask. That is all the hooks under test need; nothing else of React
 * is provided.
 */

let current = null;

/**
 * The slot of the hook being called in the current render.
 *
 * @param {() => Object} init Creates the slot on the first render.
 * @return {Object} The slot.
 */
function slot( init ) {
	if ( ! current ) {
		throw new Error( 'Hooks can only be called inside renderHook().' );
	}
	const instance = current;
	const index = instance.index++;
	if ( instance.slots.length <= index ) {
		instance.slots.push( init() );
	}
	return instance.slots[ index ];
}

function changed( previous, next ) {
	return (
		! previous ||
		! next ||
		previous.length !== next.length ||
		next.some( ( value, i ) => ! Object.is( value, previous[ i ] ) )
	);
}

export function useState( initial ) {
	const instance = current;
	const state = slot( () => {
		const s = {
			value: typeof initial === 'function' ? initial() : initial,
		};
		s.set = ( next ) => {
			if ( instance.unmounted ) {
				return;
			}
			const value = typeof next === 'function' ? next( s.value ) : next;
			if ( ! Object.is( value, s.value ) ) {
				s.value = value;
				instance.schedule();
			}
		};
		return s;
	} );
	return [ state.value, state.set ];
}

export function useReducer( reducer, initialArg, init ) {
	const [ state, setState ] = useState( () =>
		init ? init( initialArg ) : initialArg
	);
	return [ state, ( action ) => setState( ( s ) => reducer( s, action ) ) ];
}

export function useRef( initial ) {
	return slot( () => ( { current: initial } ) );
}

export function useMemo( factory, deps ) {
	const memo = slot( () => ( { deps: undefined, value: undefined } ) );
	if ( changed( memo.deps, deps ) ) {
		memo.value = factory();
		memo.deps = deps;
	}
	return memo.value;
}

export function useCallback( fn, deps ) {
	// A stand-in for React's own; the dependencies are the caller's.
	// eslint-disable-next-line react-hooks/exhaustive-deps
	return useMemo( () => fn, deps );
}

export function useEffect( effect, deps ) {
	const instance = current;
	const e = slot( () => ( { deps: undefined, cleanup: undefined } ) );
	if ( ! deps || changed( e.deps, deps ) ) {
		e.deps = deps;
		instance.effects.push( () => {
			if ( typeof e.cleanup === 'function' ) {
				e.cleanup();
			}
			e.cleanup = effect();
		} );
	}
}

export const useLayoutEffect = useEffect;

/**
 * Renders a hook.
 *
 * @param {(props: Object) => unknown} hook    The hook call.
 * @param {Object}                     [props] Its first props.
 * @return {{result: {current: unknown}, rerender: (props: Object) => void, unmount: () => void, renders: () => number}} The handle.
 */
export function renderHook( hook, props ) {
	const result = { current: undefined };
	let renders = 0;
	const instance = {
		slots: [],
		effects: [],
		index: 0,
		props,
		busy: false,
		scheduled: false,
		dirty: false,
		unmounted: false,
	};

	const renderOnce = () => {
		instance.index = 0;
		instance.effects = [];
		current = instance;
		try {
			result.current = hook( instance.props );
		} finally {
			current = null;
		}
		renders++;
		instance.effects.forEach( ( run ) => run() );
	};

	instance.schedule = () => {
		instance.dirty = true;
		if ( ! instance.scheduled && ! instance.busy ) {
			instance.scheduled = true;
			queueMicrotask( () => {
				instance.scheduled = false;
				instance.update();
			} );
		}
	};

	instance.update = () => {
		instance.dirty = true;
		if ( instance.busy ) {
			return;
		}
		instance.busy = true;
		try {
			let guard = 0;
			while ( instance.dirty && ! instance.unmounted ) {
				instance.dirty = false;
				if ( ++guard > 100 ) {
					throw new Error( 'Too many re-renders.' );
				}
				renderOnce();
			}
		} finally {
			instance.busy = false;
		}
	};

	instance.update();

	return {
		result,
		rerender( nextProps ) {
			instance.props = nextProps;
			instance.update();
		},
		unmount() {
			instance.unmounted = true;
			instance.slots.forEach( ( s ) => {
				if ( s && typeof s.cleanup === 'function' ) {
					s.cleanup();
				}
			} );
		},
		renders: () => renders,
	};
}

export default {
	useState,
	useReducer,
	useRef,
	useMemo,
	useCallback,
	useEffect,
	useLayoutEffect,
};
