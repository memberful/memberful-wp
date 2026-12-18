/**
 * The Sign-in Test page. Clicking "Run test" asks the plugin to start a run, sends the test
 * code to Memberful, and reports Memberful's answer to the plugin, which returns the sign-in
 * check's result. Then it loads the site's pages signed out and signed in, and reports what
 * it saw to the plugin, which returns the cache check's result and saves both.
 */
( function () {
  const config = window.memberfulSignInTest;
  const button = document.getElementById( 'memberful-sign-in-test-run' );

  if ( ! config || ! button ) {
    return;
  }

  const error = document.getElementById( 'memberful-sign-in-test-error' );
  const results = document.getElementById( 'memberful-sign-in-test-results' );
  const signIn = document.getElementById( 'memberful-sign-in-test-sign-in' );
  const running = document.getElementById( 'memberful-sign-in-test-running' );
  const cache = document.getElementById( 'memberful-sign-in-test-cache' );
  const cacheWaiting = document.getElementById( 'memberful-sign-in-test-cache-waiting' );
  const cacheRunning = document.getElementById( 'memberful-sign-in-test-cache-running' );

  async function post( action, data ) {
    const body = new URLSearchParams( Object.assign( { action, nonce: config.nonce }, data ) );
    const json = await fetch( config.ajaxUrl, { method: 'POST', body, credentials: 'same-origin' } )
      .then( ( response ) => response.json() )
      .catch( () => null );

    if ( ! json || ! json.success ) {
      throw new Error( json && json.data && json.data.message ? json.data.message : config.labels.failed );
    }

    return json.data;
  }

  // Form-encoded, so the browser sends it without a CORS preflight.
  async function askMemberful( start ) {
    try {
      const response = await fetch( start.endpoint, {
        method: 'POST',
        credentials: 'omit',
        body: new URLSearchParams( {
          client_id: start.client_id,
          test_code: start.test_code,
          signature: start.signature,
        } ),
      } );

      return { memberful_status: String( response.status ), memberful_body: await response.text() };
    } catch ( e ) {
      return { browser_error: String( e ) };
    }
  }

  // Loads a page the way a visit does: through the browser's own cache, with no request
  // headers that tell caches to skip themselves.
  async function loadPage( url, credentials ) {
    // An observer gets this load's timing even when wp-admin's resource timing buffer is full.
    // `performance.getEntriesByName()` wouldn't.
    let observer;
    const timingArrives = new Promise( ( resolve ) => {
      observer = new window.PerformanceObserver( ( list ) => {
        const href = new URL( url, window.location.href ).href;
        const entry = list.getEntries().find( ( { name } ) => name === href );

        if ( entry ) {
          resolve( entry );
        }
      } );
    } );
    observer.observe( { type: 'resource' } );

    try {
      const response = await fetch( url, { credentials, cache: 'default' } );
      const html = await response.text();
      const marker = new window.DOMParser()
        .parseFromString( html, 'text/html' )
        .querySelector( 'meta[name="' + config.cache.marker + '"]' );
      const content = marker ? marker.getAttribute( 'content' ) : null;
      // The timing can arrive a few milliseconds after the page. The limit keeps a missing one from
      // stopping the test.
      const timing = await Promise.race( [ timingArrives, new Promise( ( resolve ) => setTimeout( resolve, 1000 ) ) ] );

      return {
        status: response.status,
        headers: Array.from( response.headers.entries() ),
        marker: content === 'yes' || content === 'no' ? content : 'missing',
        // When a page comes from the browser's own cache, Chrome and Firefox report a
        // `transferSize` of 0, and Safari reports an `encodedBodySize` of 0. Safari also reports
        // that when it asked the server and got a 304.
        from_browser: !! timing && ( timing.transferSize === 0 || timing.encodedBodySize === 0 ),
      };
    } catch ( e ) {
      return { status: 0, headers: [], marker: 'missing', error: String( e ) };
    } finally {
      observer.disconnect();
    }
  }

  // What the cache check reports: why it didn't load the pages, or what each load saw.
  async function checkCache() {
    const pages = config.cache.pages;
    const origin = ( url ) => new URL( url, window.location.href ).origin;
    const elsewhere = pages.find( ( page ) => origin( page.url ) !== window.location.origin );

    if ( elsewhere ) {
      return {
        precheck: 'address',
        admin_origin: window.location.origin,
        pages_origin: origin( elsewhere.url ),
      };
    }

    if ( ! config.cache.hasSignInCookie ) {
      return { precheck: 'cookie' };
    }

    const loaded = [];

    for ( const page of pages ) {
      loaded.push( {
        page: page.page,
        url: page.url,
        signed_out: await loadPage( page.url, 'omit' ),
        signed_in: await loadPage( page.url, 'include' ),
      } );
    }

    return { pages: JSON.stringify( loaded ) };
  }

  button.addEventListener( 'click', async function () {
    const before = {
      label: button.textContent,
      primary: button.classList.contains( 'button-primary' ),
      resultsHidden: results.hidden,
      signIn: signIn.innerHTML,
      cache: cache.innerHTML,
    };

    button.disabled = true;
    button.textContent = config.labels.running;
    error.hidden = true;
    results.hidden = false;
    signIn.replaceChildren( running.content.cloneNode( true ) );
    cache.replaceChildren( cacheWaiting.content.cloneNode( true ) );

    // Once the sign-in check's result is shown, a later failure keeps it.
    let signInShown = false;

    try {
      const start = await post( config.actions.start, {} );
      const answer = await askMemberful( start );
      const signInReport = await post( config.actions.reportSignIn, Object.assign( { test_code: start.test_code }, answer ) );

      signIn.innerHTML = signInReport.html;
      signInShown = true;
      cache.replaceChildren( cacheRunning.content.cloneNode( true ) );

      const loads = await checkCache();
      const cacheReport = await post( config.actions.reportCache, Object.assign( { test_code: start.test_code }, loads ) );

      cache.innerHTML = cacheReport.html;
      button.textContent = config.labels.again;
      button.classList.remove( 'button-primary' );
    } catch ( e ) {
      error.querySelector( 'p' ).textContent = e.message;
      error.hidden = false;

      if ( signInShown ) {
        // The previous cache result belongs to another run, so it isn't shown beside this one.
        cache.replaceChildren();
        button.textContent = config.labels.again;
        button.classList.remove( 'button-primary' );
      } else {
        results.hidden = before.resultsHidden;
        signIn.innerHTML = before.signIn;
        cache.innerHTML = before.cache;
        button.textContent = before.label;
        button.classList.toggle( 'button-primary', before.primary );
      }
    } finally {
      button.disabled = false;
    }
  } );
} )();
