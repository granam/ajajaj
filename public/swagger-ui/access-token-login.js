'use strict';

/*
 * Swagger UI's Authorize dialog, made easier for the access token: the field takes the token with
 * or without `Bearer `, and an e-mail and password log in and authorize in one step.
 * The credentials stay in this component: whatever reaches the dialog's state is persisted.
 */
(() => {
    const script = document.currentScript;
    const originalBundle = window.SwaggerUIBundle;

    if (!script || typeof originalBundle !== 'function') {
        return;
    }

    const schemeName = script.dataset.scheme;
    const loginUrl = script.dataset.loginUrl;

    // Swagger UI itself sends `Authorization: Bearer <value>`, so the value must be the bare token.
    // A JWT holds no whitespace, so a line break from a wrapped copy is dropped too.
    function bareToken(input) {
        return input.trim().replace(/^bearer(\s+|$)/i, '').replace(/\s+/g, '');
    }

    function problemMessage(problem, status) {
        if (problem && typeof problem.detail === 'string' && problem.detail !== '') {
            return problem.detail;
        }
        if (problem && typeof problem.title === 'string' && problem.title !== '') {
            return problem.title;
        }

        return `Logging in failed with status ${status}.`;
    }

    function accessTokenAuth(system) {
        const React = system.React;
        const element = React.createElement;

        return function AccessTokenAuth(props) {
            const { name, schema, authorized, onChange, getComponent, errSelectors, authSelectors } = props;
            const [email, setEmail] = React.useState('');
            const [password, setPassword] = React.useState('');
            const [loginError, setLoginError] = React.useState(null);
            const [loggingIn, setLoggingIn] = React.useState(false);

            const Markdown = getComponent('Markdown', true);
            const JumpToPath = getComponent('JumpToPath', true);
            const AuthError = getComponent('authError');
            const isAuthorized = Boolean(authorized?.getIn([name, 'value']));
            const errors = errSelectors.allErrors().filter((error) => error.get('authId') === name);

            const canLogIn = !loggingIn && email !== '' && password !== '';

            async function logIn() {
                if (!canLogIn) {
                    return;
                }
                setLoggingIn(true);
                setLoginError(null);
                let response;
                let body;
                try {
                    response = await fetch(loginUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                        body: JSON.stringify({ email, password }),
                    });
                    body = await response.json().catch(() => null);
                } catch (error) {
                    setLoginError(`Logging in failed: ${error.message}`);

                    return;
                } finally {
                    setLoggingIn(false);
                }

                if (!response.ok || !body || typeof body.accessToken !== 'string') {
                    setLoginError(problemMessage(body, response.status));

                    return;
                }
                system.getSystem().authActions.authorizeWithPersistOption({
                    [name]: { name, schema, value: body.accessToken },
                });
            }

            // Enter would otherwise submit the dialog's form, which knows nothing of these fields.
            function logInOnEnter(event) {
                if (event.key !== 'Enter' || event.nativeEvent.isComposing) {
                    return;
                }
                event.preventDefault();
                if (!event.repeat) {
                    logIn();
                }
            }

            const Row = getComponent('Row');
            const Col = getComponent('Col');

            function field(id, label, input) {
                return element(Row, null, element('label', { htmlFor: id }, label), element(Col, null, element('input', { id, ...input })));
            }

            const heading = element(
                'h4',
                null,
                element('code', null, name),
                '  (http, Bearer)',
                element(JumpToPath, { path: authSelectors.selectAuthPath(name) }),
            );
            const description = element(Row, null, element(Markdown, { source: schema.get('description') }));
            const errorList = errors.valueSeq().map((error, index) => element(AuthError, { error, key: index }));

            if (isAuthorized) {
                return element(
                    'div',
                    null,
                    heading,
                    element('h6', null, 'Authorized'),
                    description,
                    element(Row, null, element('label', null, 'Access token:'), element('code', null, ' ****** ')),
                    errorList,
                );
            }

            return element(
                'div',
                null,
                heading,
                description,
                field('auth-bearer-value', 'Access token:', {
                    type: 'text',
                    required: true,
                    autoFocus: true,
                    placeholder: 'eyJ… or Bearer eyJ…',
                    onChange: (event) => onChange({ name, schema, value: bareToken(event.target.value) }),
                }),
                element(
                    'div',
                    { className: 'access-token-login', style: { marginTop: '2em' } },
                    element(Row, null, element('p', null, 'Or log in, and the access token it returns is used:')),
                    // Not type email: the dialog's form would refuse to submit a pasted token over it.
                    field('auth-login-email', 'E-mail:', {
                        type: 'text',
                        inputMode: 'email',
                        autoComplete: 'username',
                        value: email,
                        onChange: (event) => setEmail(event.target.value),
                        onKeyDown: logInOnEnter,
                    }),
                    field('auth-login-password', 'Password:', {
                        type: 'password',
                        autoComplete: 'current-password',
                        value: password,
                        onChange: (event) => setPassword(event.target.value),
                        onKeyDown: logInOnEnter,
                    }),
                    element(
                        Row,
                        null,
                        element(
                            'button',
                            {
                                type: 'button',
                                className: 'btn modal-btn auth authorize',
                                disabled: !canLogIn,
                                onClick: logIn,
                            },
                            loggingIn ? 'Logging in…' : 'Log in',
                        ),
                    ),
                    loginError === null
                        ? null
                        : element(Row, null, element('div', { className: 'errors' }, element('span', null, loginError))),
                ),
                errorList,
            );
        };
    }

    function accessTokenLoginPlugin(system) {
        const AccessTokenAuth = accessTokenAuth(system);

        return {
            wrapComponents: {
                HttpAuth: (OriginalHttpAuth) => (props) => props.name === schemeName
                    ? system.React.createElement(AccessTokenAuth, props)
                    : system.React.createElement(OriginalHttpAuth, props),
            },
        };
    }

    // API Platform's init script builds the UI on window.onload and takes no plugin of ours.
    window.SwaggerUIBundle = Object.assign(
        (configuration) => originalBundle({
            ...configuration,
            plugins: (configuration.plugins || []).concat([accessTokenLoginPlugin]),
        }),
        originalBundle,
    );
})();
