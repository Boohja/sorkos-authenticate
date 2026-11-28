(() => {
    const decode = (value) => Uint8Array.from(
        atob(value.replace(/-/g, '+').replace(/_/g, '/')),
        (byte) => byte.charCodeAt(0),
    );
    const encode = (value) => btoa(String.fromCharCode(...new Uint8Array(value)))
        .replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');

    function publicKeyOptions(options) {
        const key = options.publicKey;
        key.challenge = decode(key.challenge);
        if (key.user) {
            key.user.id = decode(key.user.id);
        }
        for (const credential of [...(key.excludeCredentials || []), ...(key.allowCredentials || [])]) {
            credential.id = decode(credential.id);
        }
        return options;
    }

    function credentialData(credential, registration) {
        const data = {
            type: credential.type,
            rawId: encode(credential.rawId),
            response: { clientDataJSON: encode(credential.response.clientDataJSON) },
        };
        if (registration) {
            data.response.attestationObject = encode(credential.response.attestationObject);
        } else {
            data.response.authenticatorData = encode(credential.response.authenticatorData);
            data.response.signature = encode(credential.response.signature);
            data.response.userHandle = credential.response.userHandle ? encode(credential.response.userHandle) : null;
        }
        return data;
    }

    async function post(path, body) {
        const response = await fetch(path, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            redirect: 'error',
            body: JSON.stringify(body),
        });
        const data = await response.json();
        if (!response.ok) {
            throw new Error(data.error);
        }
        return data;
    }

    const supported = window.isSecureContext && typeof window.PublicKeyCredential === 'function';

    document.querySelectorAll('[data-passkey-ui]').forEach((section) => {
        const status = section.querySelector('[data-passkey-status]');
        const add = section.querySelector('[data-passkey-add]');
        const label = add?.querySelector('[name="passkey_label"]');
        const actions = [...section.querySelectorAll('[data-passkey-action]')];
        const endpoint = section.dataset.passkeyUi;
        const flow = section.dataset.passkeyFlow || '';
        let busy = false;

        function message(text, error = false) {
            status.textContent = text;
            status.hidden = false;
            status.classList.toggle('error', error);
        }

        async function activate(button) {
            if (busy) {
                return;
            }

            const action = button.dataset.passkeyAction;
            if (action === 'delete' && !window.confirm(section.dataset.passkeyConfirm)) {
                return;
            }

            busy = true;
            actions.forEach((control) => { control.disabled = true; });
            button.classList.add('is-loading');
            message(section.dataset.passkeyPending);

            try {
                let result;
                if (action === 'delete') {
                    result = await post(endpoint + '/delete', { id: button.dataset.passkeyId });
                } else {
                    const registration = action === 'create';
                    const options = publicKeyOptions(await post(endpoint + '/options', { flow }));
                    const credential = registration
                        ? await navigator.credentials.create(options)
                        : await navigator.credentials.get(options);

                    if (!credential) {
                        throw new Error('cancelled');
                    }

                    const data = credentialData(credential, registration);
                    result = await post(endpoint + '/verify', { ...data, flow, label: label?.value || '' });
                }

                window.location.assign(result.redirect);
                return;
            } catch (error) {
                if (error.message === 'reauth') {
                    window.location.assign('/login?confirm=1');
                    return;
                }
                if (error.name === 'NotAllowedError' || error.name === 'AbortError' || error.message === 'cancelled') {
                    message(section.dataset.passkeyCancelled, true);
                } else {
                    message(
                        error.message === 'expired' ? section.dataset.passkeyExpired : section.dataset.passkeyError,
                        true,
                    );
                }
            } finally {
                button.classList.remove('is-loading');
                actions.forEach((control) => { control.disabled = false; });
                busy = false;
            }
        }

        actions.forEach((button) => {
            const action = button.dataset.passkeyAction;
            if (action === 'delete' || (supported && action === 'get')) {
                button.hidden = false;
                button.addEventListener('click', () => activate(button));
            }
        });

        if (add && supported) {
            add.hidden = false;
            add.addEventListener('submit', (event) => {
                event.preventDefault();
                activate(add.querySelector('[data-passkey-action]'));
            });
        } else if (add) {
            message(section.dataset.passkeyUnsupported);
        }
    });
})();
