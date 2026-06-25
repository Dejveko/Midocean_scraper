/* global Chart, GPTracker */
( function () {
	'use strict';

	// Conversion factors from EUR/gram (how data is stored).
	var UNITS = {
		g:  { factor: 1,            label: 'g',  decimals: 2 },
		oz: { factor: 31.1034768,   label: 'oz', decimals: 2 },
		kg: { factor: 1000,         label: 'kg', decimals: 0 },
	};

	var CURRENCIES = {
		eur: { code: 'EUR', label: 'EUR' },
		usd: { code: 'USD', label: 'USD' },
	};

	function getUnit( widget ) {
		return widget._unit || 'g';
	}

	function getCurrency( widget ) {
		return widget._currency === 'usd' ? 'usd' : 'eur';
	}

	function fxRate( widget ) {
		// USD per 1 EUR; 1 keeps EUR values unchanged.
		return getCurrency( widget ) === 'usd' ? ( widget._rate || 1 ) : 1;
	}

	// WP can serialize the rate as a numeric string; coerce defensively.
	function applyRate( widget, raw ) {
		var r = parseFloat( raw );
		if ( ! isNaN( r ) && r > 0 ) {
			widget._rate = r;
		}
	}

	// Turn an internal EUR/gram value into the chosen currency + unit.
	function displayValue( widget, eur_per_gram, unit ) {
		return eur_per_gram * fxRate( widget ) * ( UNITS[ unit ] || UNITS.g ).factor;
	}

	// Format an already-converted value as a currency string.
	function fmtCurrency( widget, value, unit ) {
		var u = UNITS[ unit ] || UNITS.g;
		return new Intl.NumberFormat( undefined, {
			style: 'currency', currency: CURRENCIES[ getCurrency( widget ) ].code,
			minimumFractionDigits: u.decimals,
			maximumFractionDigits: u.decimals,
		} ).format( value );
	}

	// Convenience: EUR/gram -> formatted string in the widget's currency/unit.
	function displayFormat( widget, eur_per_gram, unit ) {
		return fmtCurrency( widget, displayValue( widget, eur_per_gram, unit ), unit );
	}

	function fetchData( range ) {
		var url = GPTracker.rest + '?range=' + encodeURIComponent( range );
		return fetch( url, { headers: { Accept: 'application/json' } } ).then( function ( r ) {
			if ( ! r.ok ) throw new Error( 'HTTP ' + r.status );
			return r.json();
		} );
	}

	// ── Quote display ─────────────────────────────────────────────

	function renderQuote( widget, data ) {
		var unit    = getUnit( widget );
		var priceEl = widget.querySelector( '[data-role="price"]' );
		var changeEl = widget.querySelector( '[data-role="change"]' );
		var updatedEl = widget.querySelector( '[data-role="updated"]' );

		var latest_g = null;
		if ( data.spot && typeof data.spot.price === 'number' ) {
			latest_g = data.spot.price;
		} else if ( data.history && data.history.length ) {
			latest_g = data.history[ data.history.length - 1 ][ 1 ];
		}

		priceEl.textContent = latest_g !== null
			? displayFormat( widget, latest_g, unit )
			: '—';

		if ( data.spot && typeof data.spot.change === 'number' ) {
			var chg_g = data.spot.change;
			var sign  = chg_g > 0 ? '+' : '';
			changeEl.textContent = sign + displayFormat( widget, chg_g, unit ) + ' /' + ( UNITS[ unit ] || UNITS.g ).label + ' today';
			changeEl.classList.toggle( 'is-up', chg_g >= 0 );
			changeEl.classList.toggle( 'is-down', chg_g < 0 );
		} else {
			changeEl.textContent = '';
		}

		if ( data.updated ) {
			var d = new Date( data.updated );
			updatedEl.textContent = 'Ažurirano ' + d.toLocaleString();
		}
	}

	// ── Chart ─────────────────────────────────────────────────────

	function convertedPoints( widget ) {
		var data = widget._data;
		var unit = getUnit( widget );
		var usd  = getCurrency( widget ) === 'usd';
		var uf   = ( UNITS[ unit ] || UNITS.g ).factor;

		var pts = ( data.history || [] ).map( function ( p ) {
			// History carries a real per-day USD column (index 2); use it for an
			// accurate USD chart instead of scaling EUR by today's flat rate.
			var base = ( usd && p.length > 2 ) ? p[ 2 ] : ( p[ 1 ] * ( usd ? ( widget._rate || 1 ) : 1 ) );
			return { x: p[ 0 ], y: base * uf };
		} );

		if ( data.spot && typeof data.spot.price === 'number' ) {
			var lastTs = pts.length ? pts[ pts.length - 1 ].x : 0;
			if ( data.spot.ts > lastTs ) {
				pts.push( { x: data.spot.ts, y: displayValue( widget, data.spot.price, unit ) } );
			}
		}
		return pts;
	}

	function unitLabel( widget ) {
		return CURRENCIES[ getCurrency( widget ) ].label + ' / ' + ( UNITS[ getUnit( widget ) ] || UNITS.g ).label;
	}

	function makeGradient( widget ) {
		var canvas = widget.querySelector( '[data-role="canvas"]' );
		var ctx    = canvas.getContext( '2d' );
		var g      = ctx.createLinearGradient( 0, 0, 0, canvas.height || 300 );
		g.addColorStop( 0, 'rgba(201, 162, 39, 0.35)' );
		g.addColorStop( 1, 'rgba(201, 162, 39, 0.02)' );
		return g;
	}

	// Build the full dataset list: historical line, plus the forecast band +
	// dashed projection when prediction mode is on.
	function buildDatasets( widget ) {
		var unit = getUnit( widget );
		var hist = convertedPoints( widget );

		var datasets = [ {
			label: unitLabel( widget ),
			data: hist,
			borderColor: '#c9a227',
			backgroundColor: makeGradient( widget ),
			borderWidth: 2,
			fill: true,
			pointRadius: 0,
			pointHoverRadius: 4,
			tension: 0.15,
			order: 3,
		} ];

		var fc = widget._predictOn && widget._forecast && widget._forecast.forecast;
		if ( fc && fc.length ) {
			var anchor = hist.length ? hist[ hist.length - 1 ] : null;
			var mid = [], hi = [], lo = [];
			if ( anchor ) {
				mid.push( { x: anchor.x, y: anchor.y } ); // join dashed line to last actual point
			}
			fc.forEach( function ( f ) {
				mid.push( { x: f[ 0 ], y: displayValue( widget, f[ 1 ], unit ) } );
				hi.push(  { x: f[ 0 ], y: displayValue( widget, f[ 3 ], unit ) } );
				lo.push(  { x: f[ 0 ], y: displayValue( widget, f[ 2 ], unit ) } );
			} );

			datasets.push(
				{
					label: '__band_hi', data: hi,
					borderColor: 'transparent', backgroundColor: 'rgba(224, 123, 57, 0.12)',
					borderWidth: 0, pointRadius: 0, fill: '+1', tension: 0.15, order: 5,
				},
				{
					label: '__band_lo', data: lo,
					borderColor: 'transparent', backgroundColor: 'transparent',
					borderWidth: 0, pointRadius: 0, fill: false, tension: 0.15, order: 5,
				},
				{
					label: 'Prognoza', data: mid,
					borderColor: '#e07b39', borderDash: [ 6, 4 ],
					borderWidth: 2, pointRadius: 0, pointHoverRadius: 4,
					fill: false, tension: 0.15, order: 1,
				}
			);
		}

		return datasets;
	}

	// Intraday view ticks in hours; longer ranges tick in months.
	function xTimeUnit( widget ) {
		return widget._range === '1d' ? 'hour' : 'month';
	}

	function buildChart( widget ) {
		var canvas   = widget.querySelector( '[data-role="canvas"]' );
		var datasets = buildDatasets( widget );

		if ( widget._chart ) {
			widget._chart.data.datasets = datasets;
			widget._chart.options.scales.x.time.unit = xTimeUnit( widget );
			widget._chart.update();
			return;
		}

		var ctx = canvas.getContext( '2d' );
		widget._chart = new Chart( ctx, {
			type: 'line',
			data: { datasets: datasets },
			options: {
				responsive: true,
				maintainAspectRatio: false,
				interaction: { mode: 'index', intersect: false },
				scales: {
					x: {
						type: 'time',
						time: { unit: xTimeUnit( widget ) },
						grid: { display: false },
						ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 8 },
					},
					y: {
						ticks: {
							callback: function ( v ) {
								return fmtCurrency( widget, v, getUnit( widget ) );
							},
						},
						grid: { color: 'rgba(0,0,0,0.05)' },
					},
				},
				plugins: {
					legend: { display: false },
					tooltip: {
						filter: function ( item ) {
							// Hide the invisible band helper datasets from the tooltip.
							return item.dataset.label !== '__band_hi' && item.dataset.label !== '__band_lo';
						},
						callbacks: { label: tooltipCb( widget ) },
					},
				},
			},
		} );
	}

	function tooltipCb( widget ) {
		return function ( c ) {
			var u   = UNITS[ getUnit( widget ) ] || UNITS.g;
			var val = fmtCurrency( widget, c.parsed.y, getUnit( widget ) ) + ' / ' + u.label;
			if ( c.dataset && c.dataset.label === 'Prognoza' ) {
				val += ' (prognoza)';
			}
			return val;
		};
	}

	// ── Live polling ──────────────────────────────────────────────

	var POLL_INTERVAL = 5000; // ms

	function fetchSpot() {
		return fetch( GPTracker.spotRest, { headers: { Accept: 'application/json' }, cache: 'no-store' } )
			.then( function (r) { if ( ! r.ok ) throw new Error( r.status ); return r.json(); } );
	}

	function applySpotUpdate( widget, spot, rate ) {
		if ( ! spot || typeof spot.price !== 'number' ) return;

		applyRate( widget, rate ); // keep the live FX rate fresh for USD display

		// Merge new spot into stored data and re-render quote.
		var prev = widget._data && widget._data.spot ? widget._data.spot.price : null;
		widget._data.spot = spot;
		renderQuote( widget, widget._data );

		// Update the last chart point if the price actually changed.
		if ( widget._chart && prev !== spot.price ) {
			var ds  = widget._chart.data.datasets[ 0 ];
			var pts = ds.data;
			var unit = getUnit( widget );
			var newY = displayValue( widget, spot.price, unit );

			if ( pts.length && pts[ pts.length - 1 ].x === spot.ts ) {
				pts[ pts.length - 1 ].y = newY;
			} else {
				pts.push( { x: spot.ts, y: newY } );
			}
			widget._chart.update( 'none' ); // 'none' = no animation for live ticks

			// Flash the price element briefly so the user sees it changed.
			var priceEl = widget.querySelector( '[data-role="price"]' );
			priceEl.classList.add( 'gptracker-price--flash' );
			setTimeout( function () { priceEl.classList.remove( 'gptracker-price--flash' ); }, 600 );
		}
	}

	function startPolling( widget ) {
		var timer = null;

		function tick() {
			if ( document.hidden ) return; // pause when tab not visible
			fetchSpot()
				.then( function (data) { applySpotUpdate( widget, data.spot, data.rate ); } )
				.catch( function () {} ); // silently ignore network errors during polling
		}

		function schedule() { timer = setInterval( tick, POLL_INTERVAL ); }
		function pause()    { clearInterval( timer ); timer = null; }

		schedule();

		document.addEventListener( 'visibilitychange', function () {
			if ( document.hidden ) {
				pause();
			} else {
				tick();      // immediate refresh when tab regains focus
				schedule();
			}
		} );
	}

	// ── Prediction ────────────────────────────────────────────────

	function fetchPredict() {
		return fetch( GPTracker.predictRest, { headers: { Accept: 'application/json' } } )
			.then( function ( r ) { if ( ! r.ok ) throw new Error( r.status ); return r.json(); } );
	}

	function renderForecast( widget, p ) {
		var unit = getUnit( widget );

		var accWrap = widget.querySelector( '[data-role="accuracy-wrap"]' );
		var accEl   = widget.querySelector( '[data-role="forecast-accuracy"]' );
		if ( accEl ) {
			accEl.textContent = ( p.accuracy != null ) ? Math.round( p.accuracy ) + ' %' : 'n/a';
		}
		if ( accWrap ) { accWrap.hidden = false; }

		var sumEl = widget.querySelector( '[data-role="forecast-summary"]' );
		if ( sumEl && p.target ) {
			var mid = displayFormat( widget, p.target.mid, unit );
			var lo  = displayFormat( widget, p.target.low, unit );
			var hi  = displayFormat( widget, p.target.high, unit );
			var trendTxt = p.trend === 'up'   ? '<span class="gptracker-trend is-up">rast ▲</span>'
			             : p.trend === 'down' ? '<span class="gptracker-trend is-down">pad ▼</span>'
			             :                      '<span class="gptracker-trend">stabilno ◆</span>';
			var sign = p.change_pct > 0 ? '+' : '';
			sumEl.innerHTML = 'Za <strong>' + p.horizon_days + ' dana</strong>: ' +
				'<strong>' + mid + '</strong> / ' + ( UNITS[ unit ] || UNITS.g ).label +
				' <span class="gptracker-fc-range">(' + lo + ' – ' + hi + ')</span> &middot; ' +
				'očekivana promjena ' + sign + p.change_pct + '% &middot; ' + trendTxt;
		}

		var sentEl = widget.querySelector( '[data-role="forecast-sentiment"]' );
		if ( sentEl && p.sentiment ) {
			var cls = p.sentiment.label === 'pozitivno' ? 'pos'
			        : p.sentiment.label === 'negativno' ? 'neg' : 'neu';
			sentEl.textContent = 'sentiment: ' + p.sentiment.label;
			sentEl.className = 'gptracker-news__sentiment tone-' + cls;
		}

		var newsEl = widget.querySelector( '[data-role="forecast-news"]' );
		if ( newsEl ) {
			newsEl.innerHTML = '';
			if ( ! p.news || ! p.news.length ) {
				var empty = document.createElement( 'li' );
				empty.className = 'gptracker-news-item';
				empty.textContent = 'Trenutno nema dostupnih vijesti.';
				newsEl.appendChild( empty );
			} else {
				p.news.forEach( function ( n ) {
					var li = document.createElement( 'li' );
					li.className = 'gptracker-news-item tone-' +
						( n.tone > 0 ? 'pos' : ( n.tone < 0 ? 'neg' : 'neu' ) );
					var a = document.createElement( 'a' );
					a.href = n.link || '#';
					a.target = '_blank';
					a.rel = 'noopener noreferrer';
					a.textContent = n.title;
					li.appendChild( a );
					newsEl.appendChild( li );
				} );
			}
		}
	}

	function setPredict( widget, on ) {
		var panel   = widget.querySelector( '[data-role="forecast-panel"]' );
		var accWrap = widget.querySelector( '[data-role="accuracy-wrap"]' );

		if ( on ) {
			widget._predictOn = true;
			widget.classList.add( 'is-predicting' );
			if ( widget._forecast ) {
				// Already have data — just show it.
				renderForecast( widget, widget._forecast );
				if ( panel ) { panel.hidden = false; }
				buildChart( widget );
				return;
			}
			fetchPredict()
				.then( function ( p ) {
					widget._forecast = p;
					applyRate( widget, p.rate );
					renderForecast( widget, p );
					if ( panel ) { panel.hidden = false; }
					buildChart( widget );
				} )
				.catch( function () {
					widget._predictOn = false;
					var toggle = widget.querySelector( '[data-role="predict-toggle"]' );
					if ( toggle ) { toggle.checked = false; }
					widget.classList.remove( 'is-predicting' );
					var errEl = widget.querySelector( '[data-role="error"]' );
					if ( errEl ) {
						errEl.textContent = 'Predviđanje trenutno nije dostupno.';
						errEl.hidden = false;
					}
				} );
		} else {
			widget._predictOn = false;
			widget.classList.remove( 'is-predicting' );
			if ( panel ) { panel.hidden = true; }
			if ( accWrap ) { accWrap.hidden = true; }
			buildChart( widget );
		}
	}

	// ── Load / reload ─────────────────────────────────────────────

	function render( widget ) {
		var data = widget._data;
		if ( ! data ) return;
		renderQuote( widget, data );
		buildChart( widget );
		if ( widget._predictOn && widget._forecast ) {
			renderForecast( widget, widget._forecast );
		}
	}

	function load( widget, range ) {
		widget._range = range;
		var errEl = widget.querySelector( '[data-role="error"]' );
		errEl.hidden = true;
		widget.classList.add( 'is-loading' );

		return fetchData( range )
			.then( function ( data ) {
				widget._data = data;
				applyRate( widget, data.rate );
				render( widget );
			} )
			.catch( function () { errEl.hidden = false; } )
			.finally( function () { widget.classList.remove( 'is-loading' ); } );
	}

	// ── Sources panel ─────────────────────────────────────────────

	function initSources( widget ) {
		var toggle = widget.querySelector( '[data-role="sources-toggle"]' );
		var panel  = widget.querySelector( '[data-role="sources-panel"]' );
		if ( ! toggle || ! panel ) return;

		toggle.addEventListener( 'click', function () {
			var open = panel.hidden === false;
			panel.hidden = open;
			toggle.setAttribute( 'aria-expanded', String( ! open ) );
			toggle.classList.toggle( 'is-open', ! open );
		} );
	}

	// ── Init ──────────────────────────────────────────────────────

	function init( widget ) {
		var range = widget.getAttribute( 'data-range' ) || '1y';
		widget._range = range;
		widget._unit = widget.getAttribute( 'data-unit' ) || 'g';
		widget._currency = widget.getAttribute( 'data-currency' ) === 'usd' ? 'usd' : 'eur';
		widget._rate = 1;

		// Range buttons
		widget.querySelectorAll( '.gptracker-range-btn' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				widget.querySelectorAll( '.gptracker-range-btn' ).forEach( function ( b ) {
					b.classList.toggle( 'is-active', b === btn );
				} );
				load( widget, btn.getAttribute( 'data-range' ) );
			} );
		} );

		// Unit buttons — no re-fetch, just re-render with converted data
		widget.querySelectorAll( '.gptracker-unit-btn' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				widget._unit = btn.getAttribute( 'data-unit' );
				widget.querySelectorAll( '.gptracker-unit-btn' ).forEach( function ( b ) {
					b.classList.toggle( 'is-active', b === btn );
				} );
				render( widget );
			} );
		} );

		// Currency buttons — no re-fetch, just re-render in the chosen currency
		widget.querySelectorAll( '.gptracker-cur-btn' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				widget._currency = btn.getAttribute( 'data-cur' ) === 'usd' ? 'usd' : 'eur';
				widget.querySelectorAll( '.gptracker-cur-btn' ).forEach( function ( b ) {
					b.classList.toggle( 'is-active', b === btn );
				} );
				render( widget );
			} );
		} );

		// Prediction toggle
		var predictToggle = widget.querySelector( '[data-role="predict-toggle"]' );
		if ( predictToggle ) {
			predictToggle.addEventListener( 'change', function () {
				setPredict( widget, predictToggle.checked );
			} );
		}

		initSources( widget );
		load( widget, range ).then( function () { startPolling( widget ); } );
	}

	function boot() {
		if ( typeof Chart === 'undefined' ) return;
		document.querySelectorAll( '.gptracker-widget' ).forEach( init );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();
