/* S3 Site Backup admin: provider switch, two-step connect with live checklist, run polling. */
( function () {
	'use strict';

	var cfg = window.S3B || {};
	var t = cfg.i18n || {};
	var root = document.querySelector( '.wrap.s3b' );
	if ( ! root ) {
		return;
	}

	/* ---------------------------------------------------------------- provider switch */

	function showProvider( p ) {
		root.querySelectorAll( '[data-for]' ).forEach( function ( el ) {
			el.hidden = el.getAttribute( 'data-for' ).split( ' ' ).indexOf( p ) === -1;
		} );
		var detected = document.getElementById( 's3b-detected' );
		if ( detected ) {
			detected.setAttribute( 'data-provider', p );
		}
	}

	var form = document.getElementById( 's3b-connect' );
	var detectedPanel = document.getElementById( 's3b-detected' );
	if ( detectedPanel ) {
		showProvider( detectedPanel.getAttribute( 'data-provider' ) );
	}

	/* ---------------------------------------------------------------- connect flow */

	if ( form ) {
		var submit = document.getElementById( 's3b-connect-submit' );
		var help = document.getElementById( 's3b-help' );
		var checklist = document.getElementById( 's3b-checklist' );
		var picker = document.getElementById( 's3b-bucket-picker' );
		var list = document.getElementById( 's3b-bucket-list' );
		var createRow = document.getElementById( 's3b-bucket-create' );
		var newBucket = document.getElementById( 's3b-new-bucket' );
		var typed = document.getElementById( 's3b-bucket-typed' );
		var typedInput = document.getElementById( 's3b-bucket-name' );
		var formError = document.getElementById( 's3b-form-error' );
		var connected = document.getElementById( 's3b-connected' );
		var state = { phase: 'detect', canList: false, mode: '' };

		var provider = function () {
			var checked = form.querySelector( 'input[name="provider"]:checked' );
			return checked ? checked.value : 'r2';
		};

		form.querySelectorAll( 'input[name="provider"]' ).forEach( function ( radio ) {
			radio.addEventListener( 'change', function () {
				showProvider( radio.value );
				reset();
			} );
		} );

		// Pasting a new URL or key restarts detection.
		form.querySelectorAll( 'input[name="s3_url"], input[name="endpoint"], input[name="access_key"], input[name="secret_key"]' ).forEach( function ( input ) {
			input.addEventListener( 'input', function () {
				clearFieldError( input.name );
				if ( 'detect' !== state.phase ) {
					reset();
				}
			} );
		} );

		if ( newBucket ) {
			newBucket.addEventListener( 'focus', function () {
				createRow.querySelector( 'input[type="radio"]' ).checked = true;
			} );
		}

		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			clearErrors();
			if ( 'detect' === state.phase ) {
				detect();
			} else {
				var choice = chosenBucket();
				if ( ! choice.bucket ) {
					showBucketError( t.chooseBucket );
					return;
				}
				connect( choice.bucket, choice.create );
			}
		} );

		function reset() {
			state = { phase: 'detect', canList: false, mode: '' };
			picker.hidden = true;
			checklist.hidden = true;
			help.hidden = false;
			setButton( t.connect, false );
			clearErrors();
		}

		function rows() {
			return checklist.querySelectorAll( '.s3b-check' );
		}

		function row( id ) {
			return checklist.querySelector( '[data-row="' + id + '"]' );
		}

		function setRow( id, cls, value, note ) {
			var r = row( id );
			if ( ! r ) {
				return;
			}
			r.className = 's3b-check is-' + cls;
			var v = r.querySelector( '.s3b-check__value' );
			v.textContent = value || '';
			if ( note ) {
				var n = document.createElement( 'span' );
				n.className = 's3b-check__note';
				n.textContent = note;
				v.appendChild( n );
			}
		}

		function setButton( label, busy ) {
			submit.textContent = label;
			submit.disabled = busy;
			form.setAttribute( 'aria-busy', busy ? 'true' : 'false' );
		}

		function post( step, extra ) {
			var data = new FormData( form );
			data.append( 'action', 's3b_connect' );
			data.append( 'step', step );
			data.append( '_ajax_nonce', cfg.connectNonce );
			Object.keys( extra || {} ).forEach( function ( k ) {
				data.set( k, extra[ k ] );
			} );
			return fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data } )
				.then( function ( r ) {
					return r.json();
				} )
				.catch( function () {
					return { success: false, data: { message: t.unexpected } };
				} );
		}

		function detect() {
			help.hidden = true;
			checklist.hidden = false;
			rows().forEach( function ( r ) {
				setRow( r.getAttribute( 'data-row' ), 'working' );
			} );
			setRow( 'write', 'pending' );
			setScope( '' );
			setButton( t.checking, true );

			post( 'detect' ).then( function ( res ) {
				if ( ! res || ! res.success ) {
					fail( res && res.data );
					return;
				}
				var d = res.data.detected;
				state.canList = !! res.data.can_list;
				showDetected( d );

				if ( 'ready' === res.data.status ) {
					if ( state.canList ) {
						setRow( 'bucket', 'done', d.bucket, t.onlyBucket );
						setRow( 'keys', 'done', t.keysListed );
						setScope( t.scopeListed );
					} else {
						// Bucket came from the URL; the keys are first used by the write test.
						setRow( 'bucket', 'done', d.bucket, t.fromUrl );
						setRow( 'keys', 'working' );
						setScope( t.scopeFromUrl );
					}
					connect( d.bucket, false );
					return;
				}

				var need = 'need_bucket' === res.data.status;
				setRow( 'bucket', 'waiting', '', need ? t.enterBelow : t.chooseBelow );
				setRow( 'keys', 'done', need ? t.keysScoped : t.keysListed );
				setScope( need ? t.scopeLimited : t.scopeListed );
				showPicker( res.data );
				state.phase = 'choose';
				setButton( t.continue, false );
			} );
		}

		function connect( bucket, create ) {
			setRow( 'write', 'working', t.writeTest );
			if ( create ) {
				setRow( 'bucket', 'working', bucket, t.create );
			}
			if ( 'aws' === provider() ) {
				setRow( 'region', 'working', '' );
			}
			setButton( t.connecting, true );

			post( 'connect', { bucket: bucket, create: create ? '1' : '', can_list: state.canList ? '1' : '' } ).then( function ( res ) {
				if ( ! res || ! res.success ) {
					setRow( 'write', 'pending' );
					fail( res && res.data );
					if ( 'choose' === state.phase ) {
						setButton( t.continue, false );
					}
					return;
				}
				var d = res.data.detected;
				setRow( 'bucket', 'done', d.bucket );
				setRow( 'region', 'done', d.region );
				setRow( 'keys', 'done', state.canList ? t.keysListed : t.keysScoped );
				setRow( 'write', 'done', t.writeOk );
				picker.hidden = true;
				form.hidden = true;
				connected.hidden = false;
				connected.focus();
				var pill = document.getElementById( 's3b-pill' );
				if ( pill ) {
					pill.className = 's3b-pill s3b-pill--neutral';
					pill.textContent = t.connected;
				}
			} );
		}

		function showPicker( data ) {
			picker.hidden = false;
			list.textContent = '';
			typed.hidden = true;
			createRow.hidden = false;
			state.mode = data.status;

			if ( 'need_bucket' === data.status ) {
				list.hidden = true;
				createRow.hidden = true;
				typed.hidden = false;
				setLegendNote( t.needBucket );
				typedInput.focus();
				return;
			}

			list.hidden = ! data.buckets.length;
			setLegendNote( data.buckets.length ? t.chooseBucket : t.noBuckets );
			data.buckets.forEach( function ( name, i ) {
				var label = document.createElement( 'label' );
				var input = document.createElement( 'input' );
				input.type = 'radio';
				input.name = 'bucket_choice';
				input.value = name;
				if ( 0 === i ) {
					input.checked = true;
				}
				label.appendChild( input );
				label.appendChild( document.createTextNode( name ) );
				list.appendChild( label );
			} );
			newBucket.value = data.suggested || '';
			if ( ! data.buckets.length ) {
				createRow.querySelector( 'input[type="radio"]' ).checked = true;
			}
			var first = picker.querySelector( 'input[type="radio"]:checked' );
			if ( first ) {
				first.focus();
			}
		}

		function showDetected( d ) {
			setRow( 'account', d.account ? 'done' : 'pending', d.account ? d.account.slice( 0, 8 ) + '…' + d.account.slice( -5 ) : '' );
			setRow( 'jurisdiction', d.jurisdiction ? 'done' : 'pending', d.jurisdiction );
			setRow( 'endpoint', d.endpoint ? 'done' : 'pending', d.endpoint );
			setRow( 'region', d.region ? 'done' : 'pending', d.region );
			setRow( 'folder', d.folder ? 'done' : 'pending', d.folder );
		}

		function setScope( text ) {
			var el = document.getElementById( 's3b-scope' );
			el.textContent = text;
			el.hidden = ! text;
		}

		/** The checklist row a failure belongs to. */
		function failedRow( err ) {
			var byField = { access_key: 'keys', secret_key: 'keys', s3_url: 'account', endpoint: 'endpoint', bucket: 'bucket' };
			if ( err.field && byField[ err.field ] && row( byField[ err.field ] ) && ! row( byField[ err.field ] ).hidden ) {
				return byField[ err.field ];
			}
			return 'connect' === err.step ? 'write' : 'keys';
		}

		function setLegendNote( text ) {
			var legend = document.getElementById( 's3b-bucket-legend' );
			legend.textContent = text;
		}

		function chosenBucket() {
			if ( 'need_bucket' === state.mode ) {
				return { bucket: typedInput.value.trim().toLowerCase(), create: false };
			}
			var checked = picker.querySelector( 'input[name="bucket_choice"]:checked' );
			if ( ! checked ) {
				return { bucket: '', create: false };
			}
			if ( '__create' === checked.value ) {
				return { bucket: newBucket.value.trim().toLowerCase(), create: true };
			}
			return { bucket: checked.value, create: false };
		}

		function fail( err ) {
			err = err || { message: t.unexpected };
			rows().forEach( function ( r ) {
				if ( r.classList.contains( 'is-working' ) ) {
					setRow( r.getAttribute( 'data-row' ), 'pending' );
				}
			} );
			if ( 'detect' === state.phase ) {
				setButton( t.connect, false );
			}
			if ( err.detected ) {
				// Keep what the inputs already settled and mark the step that failed.
				showDetected( err.detected );
				var failed = failedRow( err );
				var r = row( failed );
				if ( r ) {
					setRow( failed, 'error', '', r.querySelector( '.s3b-check__value' ).textContent ? '' : err.message.split( '. ' )[ 0 ] );
				}
			} else if ( 'detect' === state.phase ) {
				// The inputs themselves are invalid: nothing detected, put the help back.
				checklist.hidden = true;
				help.hidden = false;
			}
			var fieldEl = err.field && form.querySelector( '[name="' + err.field + '"]' );
			if ( 'bucket' === err.field && ! picker.hidden ) {
				showBucketError( err.message );
			} else if ( fieldEl && ! fieldEl.closest( '[hidden]' ) ) {
				var box = document.getElementById( 's3b-' + err.field + '-error' );
				fieldEl.setAttribute( 'aria-invalid', 'true' );
				if ( box ) {
					box.textContent = err.message;
					box.hidden = false;
				}
				fieldEl.focus();
			} else {
				var p = formError.querySelector( 'p' );
				p.textContent = err.message;
				if ( err.detail ) {
					var code = document.createElement( 'code' );
					code.textContent = err.detail;
					p.appendChild( document.createElement( 'br' ) );
					p.appendChild( code );
				}
				formError.hidden = false;
			}
		}

		function showBucketError( message ) {
			var box = document.getElementById( 's3b-bucket-error' );
			box.textContent = message;
			box.hidden = false;
		}

		function clearFieldError( name ) {
			var input = form.querySelector( '[name="' + name + '"]' );
			var box = document.getElementById( 's3b-' + name + '-error' );
			if ( input ) {
				input.removeAttribute( 'aria-invalid' );
			}
			if ( box ) {
				box.hidden = true;
			}
		}

		function clearErrors() {
			form.querySelectorAll( '[aria-invalid]' ).forEach( function ( el ) {
				el.removeAttribute( 'aria-invalid' );
			} );
			form.querySelectorAll( '.s3b-field__error' ).forEach( function ( el ) {
				el.hidden = true;
			} );
			formError.hidden = true;
		}
	}

	/* ---------------------------------------------------------------- schedule form */

	var schedule = document.getElementById( 's3b-schedule' );
	var time = document.getElementById( 's3b-time' );
	if ( schedule && time ) {
		schedule.addEventListener( 'change', function () {
			time.disabled = 'off' === schedule.value;
		} );
	}

	/* ---------------------------------------------------------------- running backup */

	if ( '1' === root.getAttribute( 'data-running' ) ) {
		var phase = document.getElementById( 's3b-phase' );
		var url = cfg.ajaxUrl + '?action=s3b_status&_ajax_nonce=' + encodeURIComponent( cfg.statusNonce );
		var poll = function () {
			fetch( url, { credentials: 'same-origin' } )
				.then( function ( r ) {
					return r.json();
				} )
				.then( function ( res ) {
					if ( ! res.success ) {
						return;
					}
					if ( ! res.data.running ) {
						window.location.reload();
						return;
					}
					if ( phase && res.data.phase ) {
						phase.textContent = res.data.phase;
					}
					setTimeout( poll, 3000 );
				} )
				.catch( function () {
					setTimeout( poll, 8000 );
				} );
		};
		setTimeout( poll, 2000 );
	}
} )();
