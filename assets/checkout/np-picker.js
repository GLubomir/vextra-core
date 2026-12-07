/**
 * Nova Poshta picker for the Woo Checkout block (TASK-073b).
 * Plain JS (no build): wp.element, wp.data, wp.plugins, wc.blocksCheckout, wc.wcSettings. All API text is rendered as React text nodes only (SEC-126).
 */
( function () {
	'use strict';

	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var useCallback = wp.element.useCallback;
	var Fragment = wp.element.Fragment;
	var data = wp.data;
	var bc = window.wc && window.wc.blocksCheckout;
	var settings = window.wc && window.wc.wcSettings;
	if ( ! bc || ! settings || ! bc.ExperimentalOrderShippingPackages ) {
		return;
	}
	var cfg = settings.getSetting( 'vextra-np_data', null );
	if ( ! cfg || ! cfg.enabled ) {
		return;
	}
	var t = cfg.i18n;
	var NS = 'vextra-np';
	var CHECKOUT = 'wc/store/checkout';
	var VALIDATION = 'wc/store/validation';
	var ERR_CITY = 'vextra-np-city';
	var ERR_WH = 'vextra-np-warehouse';
	var cache = {};
	var uid = 0;

	function fetchItems( path, params, signal ) {
		var qs = Object.keys( params ).map( function ( k ) {
			return encodeURIComponent( k ) + '=' + encodeURIComponent( params[ k ] );
		} ).join( '&' );
		var url = cfg.rest + path + '?' + qs;
		if ( cache[ url ] ) {
			return Promise.resolve( cache[ url ] );
		}
		return fetch( url, { signal: signal, credentials: 'omit', headers: { Accept: 'application/json' } } ).then( function ( r ) {
			if ( 429 === r.status ) {
				throw { kind: 'rate' };
			}
			if ( ! r.ok ) {
				throw { kind: 'error' };
			}
			return r.json();
		} ).then( function ( j ) {
			var items = j && Array.isArray( j.items ) ? j.items : [];
			cache[ url ] = items;
			return items;
		} );
	}

	/**
	 * WAI-ARIA 1.2 combobox with a listbox popup.
	 */
	function Combobox( p ) {
		var idRef = useRef( null );
		if ( null === idRef.current ) {
			uid += 1;
			idRef.current = 'vx-np-' + uid;
		}
		var id = idRef.current;
		var s = useState( p.value ? p.value.label : '' );
		var text = s[ 0 ], setText = s[ 1 ];
		var o = useState( false ), open = o[ 0 ], setOpen = o[ 1 ];
		var d = useState( false ), dirty = d[ 0 ], setDirty = d[ 1 ];
		var it = useState( [] ), items = it[ 0 ], setItems = it[ 1 ];
		var st = useState( 'idle' ), status = st[ 0 ], setStatus = st[ 1 ];
		var a = useState( -1 ), active = a[ 0 ], setActive = a[ 1 ];
		var rt = useState( 0 ), retry = rt[ 0 ], setRetry = rt[ 1 ];
		var inputRef = useRef( null );
		var rootRef = useRef( null );

		// Keep the visible text in sync when the parent changes / clears the value.
		var valueRef = p.value ? p.value.ref : '';
		useEffect( function () {
			setText( p.value ? p.value.label : '' );
			setDirty( false );
		}, [ valueRef ] );

		var query = dirty ? text.trim() : '';
		useEffect( function () {
			if ( ! open || p.disabled ) {
				return undefined;
			}
			if ( query.length < p.minChars ) {
				setItems( [] );
				setStatus( 'short' );
				return undefined;
			}
			var ctrl = new AbortController();
			var timer = setTimeout( function () {
				setStatus( 'loading' );
				p.fetcher( query, ctrl.signal ).then( function ( list ) {
					setItems( list );
					setActive( -1 );
					setStatus( list.length ? 'ok' : 'empty' );
				}, function ( e ) {
					if ( e && 'AbortError' === e.name ) {
						return;
					}
					setItems( [] );
					setStatus( e && 'rate' === e.kind ? 'rate' : 'error' );
				} );
			}, 250 );
			return function () {
				clearTimeout( timer );
				ctrl.abort();
			};
		}, [ open, query, p.fetchKey, p.disabled, retry ] );

		useEffect( function () {
			if ( ! open ) {
				return undefined;
			}
			function onDoc( e ) {
				if ( rootRef.current && ! rootRef.current.contains( e.target ) ) {
					setOpen( false );
				}
			}
			document.addEventListener( 'pointerdown', onDoc );
			return function () {
				document.removeEventListener( 'pointerdown', onDoc );
			};
		}, [ open ] );

		function choose( item ) {
			setText( item.label );
			setDirty( false );
			setOpen( false );
			setActive( -1 );
			p.onSelect( item );
		}

		function onInput( e ) {
			setText( e.target.value );
			setDirty( true );
			setOpen( true );
			if ( p.value ) {
				p.onClear();
			}
		}

		function onKey( e ) {
			var k = e.key;
			if ( 'ArrowDown' === k || 'ArrowUp' === k ) {
				e.preventDefault();
				if ( ! open ) {
					setOpen( true );
					return;
				}
				if ( ! items.length ) {
					return;
				}
				var n = 'ArrowDown' === k ? active + 1 : active - 1;
				setActive( n >= items.length ? 0 : n < 0 ? items.length - 1 : n );
			} else if ( 'Home' === k && open && items.length && -1 !== active ) {
				e.preventDefault();
				setActive( 0 );
			} else if ( 'End' === k && open && items.length && -1 !== active ) {
				e.preventDefault();
				setActive( items.length - 1 );
			} else if ( 'Enter' === k ) {
				if ( open && active >= 0 && items[ active ] ) {
					e.preventDefault();
					choose( items[ active ] );
				}
			} else if ( 'Escape' === k ) {
				if ( open ) {
					e.preventDefault();
					e.stopPropagation();
					setOpen( false );
				}
			}
		}

		function clear() {
			setText( '' );
			setDirty( false );
			setItems( [] );
			p.onClear();
			if ( inputRef.current ) {
				inputRef.current.focus();
			}
		}

		var listId = id + '-list';
		var msgId = id + '-msg';
		var errId = id + '-err';
		var showList = open && ! p.disabled;
		var message = '';
		if ( showList ) {
			if ( 'loading' === status ) {
				message = t.loading;
			} else if ( 'empty' === status ) {
				message = t.empty;
			} else if ( 'short' === status ) {
				message = t.minChars;
			} else if ( 'rate' === status ) {
				message = t.rate;
			} else if ( 'error' === status ) {
				message = t.error;
			}
		}
		var live = showList && 'ok' === status ? t.found.replace( '%d', String( items.length ) ) : message;
		var describedBy = [];
		if ( p.error ) {
			describedBy.push( errId );
		}
		if ( p.hint ) {
			describedBy.push( id + '-hint' );
		}

		return el( 'div', { className: 'vx-np__field' + ( p.error ? ' has-error' : '' ), ref: rootRef },
			el( 'label', { className: 'vx-np__label', htmlFor: id }, p.label ),
			el( 'div', { className: 'vx-np__control' },
				el( 'input', {
					ref: inputRef,
					id: id,
					className: 'vx-np__input',
					type: 'text',
					role: 'combobox',
					autoComplete: 'off',
					'aria-autocomplete': 'list',
					'aria-expanded': showList ? 'true' : 'false',
					'aria-controls': listId,
					'aria-activedescendant': showList && active >= 0 ? id + '-opt-' + active : undefined,
					'aria-invalid': p.error ? 'true' : undefined,
					'aria-describedby': describedBy.length ? describedBy.join( ' ' ) : undefined,
					'aria-required': 'true',
					disabled: p.disabled,
					placeholder: p.placeholder,
					value: text,
					onChange: onInput,
					onFocus: function () {
						if ( ! p.disabled && p.openOnFocus ) {
							setOpen( true );
						}
					},
					onClick: function () {
						if ( ! p.disabled ) {
							setOpen( true );
						}
					},
					onKeyDown: onKey,
				} ),
				text && ! p.disabled ? el( 'button', { type: 'button', className: 'vx-np__clear', 'aria-label': t.clear, onClick: clear }, '×' ) : null,
				el( 'ul', { id: listId, className: 'vx-np__list', role: 'listbox', 'aria-label': p.label, hidden: ! showList || 'ok' !== status },
					items.map( function ( item, i ) {
						return el( 'li', {
							key: item.ref,
							id: id + '-opt-' + i,
							role: 'option',
							className: 'vx-np__opt' + ( i === active ? ' is-active' : '' ),
							'aria-selected': i === active ? 'true' : 'false',
							title: item.label,
							onMouseDown: function ( e ) {
								e.preventDefault();
							},
							onClick: function () {
								choose( item );
							},
						}, el( 'span', { className: 'vx-np__opt-text' }, item.label ) );
					} )
				),
				showList && message ? el( 'div', { id: msgId, className: 'vx-np__note' + ( 'rate' === status || 'error' === status ? ' is-error' : '' ) },
					el( 'span', null, message ),
					'rate' === status || 'error' === status ? el( 'button', { type: 'button', className: 'vx-np__retry', onClick: function () {
						setRetry( retry + 1 );
					} }, t.retry ) : null
				) : null
			),
			p.hint && ! p.error ? el( 'p', { id: id + '-hint', className: 'vx-np__hint' }, p.hint ) : null,
			p.error ? el( 'p', { id: errId, className: 'vx-np__error', role: 'alert' }, p.error ) : null,
			el( 'div', { className: 'vx-np__sr', role: 'status', 'aria-live': 'polite' }, live )
		);
	}

	// One primitive (string) result per select: stable identity, no useSelect "different values" warning.
	function useFieldErrors() {
		var joined = data.useSelect( function ( select ) {
			var v = select( VALIDATION );
			var out = [ ERR_CITY, ERR_WH ].map( function ( id ) {
				var e = v.getValidationError( id );
				return e && ! e.hidden ? e.message : '';
			} );
			return out.join( '' );
		}, [] );
		return joined.split( '' );
	}

	// Selection survives a remount (Woo re-renders the shipping slot while rates reload).
	var saved = { city: null, wh: null, type: 'all' };

	function Picker() {
		var c = useState( saved.city ), city = c[ 0 ], setCity = c[ 1 ];
		var w = useState( saved.wh ), wh = w[ 0 ], setWh = w[ 1 ];
		var ty = useState( saved.type ), type = ty[ 0 ], setType = ty[ 1 ];
		var sv = useState( '' ), serverMsg = sv[ 0 ], setServerMsg = sv[ 1 ];
		var vd = data.useDispatch( VALIDATION );
		var cd = data.useDispatch( CHECKOUT );
		var errs = useFieldErrors();
		var cityErr = errs[ 0 ];
		var whErr = errs[ 1 ];
		saved.city = city;
		saved.wh = wh;
		saved.type = type;

		// Choice -> Store API extension data.
		useEffect( function () {
			cd.setExtensionData( NS, { city_ref: city ? city.ref : '', warehouse_ref: wh ? wh.ref : '' } );
		}, [ city && city.ref, wh && wh.ref ] );

		// Client-side "required": hidden errors block the submit; Woo reveals them on a submit attempt and focuses the first invalid field.
		useEffect( function () {
			if ( city ) {
				vd.clearValidationError( ERR_CITY );
			} else {
				vd.setValidationErrors( { [ ERR_CITY ]: { message: t.reqCity, hidden: true } } );
			}
			if ( wh ) {
				vd.clearValidationError( ERR_WH );
			} else {
				vd.setValidationErrors( { [ ERR_WH ]: { message: t.reqWh, hidden: true } } );
			}
			setServerMsg( '' );
		}, [ city && city.ref, wh && wh.ref ] );
		useEffect( function () {
			return data.subscribe( function () {
				var v = data.select( VALIDATION );
				var cur = saved;
				if ( ! cur.city && ! v.getValidationError( ERR_CITY ) ) {
					vd.setValidationErrors( { [ ERR_CITY ]: { message: t.reqCity, hidden: true } } );
				}
				if ( ! cur.wh && ! v.getValidationError( ERR_WH ) ) {
					vd.setValidationErrors( { [ ERR_WH ]: { message: t.reqWh, hidden: true } } );
				}
			} );
		}, [] );
		useEffect( function () {
			return function () {
				vd.clearValidationError( ERR_CITY );
				vd.clearValidationError( ERR_WH );
			};
		}, [] );

		// Server-side rejection (Store API RouteException): show the localised message inline.
		var noticeText = data.useSelect( function ( select ) {
			var n = select( 'core/notices' );
			if ( ! n || ! n.getNotices ) {
				return '';
			}
			// WC 11.3 puts Store API checkout errors in context wc/cart; older / other flows use wc/checkout.
			return [ 'wc/cart', 'wc/checkout' ].map( function ( ctx ) {
				return ( n.getNotices( ctx ) || [] ).map( function ( x ) {
					return String( x.content || '' ).replace( /<[^>]*>/g, '' ).trim();
				} ).join( '' );
			} ).join( '' );
		}, [] );
		useEffect( function () {
			var hit = '';
			noticeText.split( '' ).forEach( function ( plain ) {
				if ( plain && cfg.server.indexOf( plain ) > -1 ) {
					hit = plain;
				}
			} );
			setServerMsg( hit );
			if ( hit ) {
				// Move focus to the control the message belongs to.
				setTimeout( function () {
					var f = document.querySelector( '.vx-np .has-error input' );
					if ( f ) {
						f.focus();
					}
				}, 60 );
			}
		}, [ noticeText ] );

		var cityErrText = cityErr || ( serverMsg && ! city ? serverMsg : '' );
		var whErrText = city ? whErr || serverMsg : '';

		var cityCombo = el( Combobox, {
			label: t.city,
			placeholder: t.cityHint,
			minChars: 2,
			value: city,
			error: cityErrText,
			fetchKey: 'city-' + cfg.lang,
			fetcher: function ( q, signal ) {
				return fetchItems( 'cities', { q: q, lang: cfg.lang }, signal );
			},
			onSelect: function ( item ) {
				setCity( { ref: item.ref, label: item.label } );
				setWh( null );
			},
			onClear: function () {
				setCity( null );
				setWh( null );
			},
		} );

		var types = [ [ 'branch', t.typeBranch ], [ 'postomat', t.typePostomat ], [ 'all', t.typeAll ] ];
		var seg = el( 'div', { className: 'vx-np__seg', role: 'radiogroup', 'aria-label': t.typeLabel },
			types.map( function ( x ) {
				return el( 'button', {
					key: x[ 0 ],
					type: 'button',
					role: 'radio',
					'aria-checked': type === x[ 0 ] ? 'true' : 'false',
					className: 'vx-np__seg-btn' + ( type === x[ 0 ] ? ' is-active' : '' ),
					disabled: ! city,
					onClick: function () {
						setType( x[ 0 ] );
						setWh( null );
					},
				}, x[ 1 ] );
			} )
		);

		var whCombo = el( Combobox, {
			key: city ? city.ref : 'none',
			label: t.warehouse,
			placeholder: city ? t.warehouseFind : t.warehouseHint,
			minChars: 0,
			openOnFocus: true,
			disabled: ! city,
			value: wh,
			error: whErrText,
			fetchKey: ( city ? city.ref : '' ) + '|' + type + '|' + cfg.lang,
			fetcher: function ( q, signal ) {
				return fetchItems( 'warehouses', { city: city.ref, type: type, q: q, lang: cfg.lang }, signal );
			},
			onSelect: function ( item ) {
				setWh( { ref: item.ref, label: item.label } );
			},
			onClear: function () {
				setWh( null );
			},
		} );

		return el( 'fieldset', { className: 'vx-np', 'data-vx-np': '1' },
			el( 'legend', { className: 'vx-np__legend' }, t.title ),
			cityCombo,
			seg,
			whCombo
		);
	}

	function Slot() {
		return el( bc.ExperimentalOrderShippingPackages, null, el( Picker ) );
	}

	wp.plugins.registerPlugin( 'vextra-np-picker', { render: Slot, scope: 'woocommerce-checkout' } );
}() );
