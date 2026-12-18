/**
 * The Sign-in Test page. Clicking "Run test" asks the plugin to start a run, sends the test
 * code to Memberful, and reports Memberful's answer to the plugin, which returns the result.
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

  button.addEventListener( 'click', async function () {
    const before = {
      label: button.textContent,
      primary: button.classList.contains( 'button-primary' ),
      resultsHidden: results.hidden,
      signIn: signIn.innerHTML,
    };

    button.disabled = true;
    button.textContent = config.labels.running;
    error.hidden = true;
    results.hidden = false;
    signIn.replaceChildren( running.content.cloneNode( true ) );

    try {
      const start = await post( config.actions.start, {} );
      const answer = await askMemberful( start );
      const report = await post( config.actions.reportSignIn, Object.assign( { test_code: start.test_code }, answer ) );

      signIn.innerHTML = report.html;
      button.textContent = config.labels.again;
      button.classList.remove( 'button-primary' );
    } catch ( e ) {
      error.querySelector( 'p' ).textContent = e.message;
      error.hidden = false;
      results.hidden = before.resultsHidden;
      signIn.innerHTML = before.signIn;
      button.textContent = before.label;
      button.classList.toggle( 'button-primary', before.primary );
    } finally {
      button.disabled = false;
    }
  } );
} )();
