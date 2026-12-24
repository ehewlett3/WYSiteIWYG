// Passkeys on the sign-in and My Account pages. The browser signs the server's challenge and an ordinary
// form sends the result. Without this file, or where passkeys aren't supported, the forms stay hidden.
(() => {
  "use strict";
  if (!window.isSecureContext || !("PublicKeyCredential" in window) || !navigator.credentials) return;

  const toBytes = (text) => Uint8Array.from(atob(text.replace(/-/g, "+").replace(/_/g, "/")), (c) => c.charCodeAt(0));
  const toText = (buffer) => btoa(Array.from(new Uint8Array(buffer), (b) => String.fromCharCode(b)).join(""))
    .replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
  const ids = (list) => list.map((id) => ({ type: "public-key", id: toBytes(id) }));

  function problem(form, error) {
    const box = form.querySelector("[data-ws-passkey-error]");
    box.textContent = error.friendly
      || (error.name === "InvalidStateError" ? "This device already has a passkey for your account."
        : error.name === "NotAllowedError" || error.name === "AbortError" ? "That was cancelled or took too long. You can try again."
          : "Passkeys didn't work on this device. Please use your password.");
    box.hidden = false;
  }

  document.querySelectorAll("[data-ws-passkey-unsupported]").forEach((el) => { el.hidden = true; });

  const getForm = document.querySelector("[data-ws-passkey-get]");
  if (getForm) {
    getForm.hidden = false;
    const o = JSON.parse(getForm.dataset.wsPasskeyGet);
    let waiting = null; // the quiet request behind the username box
    const ask = async (extra) => {
      const c = await navigator.credentials.get({
        publicKey: { challenge: toBytes(o.challenge), rpId: o.rpId, allowCredentials: ids(o.allow), userVerification: "required" },
        ...extra,
      });
      const f = getForm.elements;
      f.credential.value = toText(c.rawId);
      f.client_data.value = toText(c.response.clientDataJSON);
      f.auth_data.value = toText(c.response.authenticatorData);
      f.signature.value = toText(c.response.signature);
      f.user_handle.value = c.response.userHandle ? toText(c.response.userHandle) : "";
      getForm.submit();
    };
    getForm.querySelector("[data-ws-passkey-button]").addEventListener("click", () => {
      waiting?.abort();
      ask({}).catch((e) => problem(getForm, e));
    });
    // Offer saved passkeys among the username box's own suggestions.
    if (document.querySelector('[autocomplete~="webauthn"]') && PublicKeyCredential.isConditionalMediationAvailable) {
      PublicKeyCredential.isConditionalMediationAvailable().then((yes) => {
        if (!yes) return;
        waiting = new AbortController();
        ask({ mediation: "conditional", signal: waiting.signal }).catch(() => {});
      });
    }
  }

  const createForm = document.querySelector("[data-ws-passkey-create]");
  if (createForm) {
    createForm.hidden = false;
    createForm.addEventListener("submit", async (event) => {
      event.preventDefault();
      const button = createForm.querySelector("button");
      const password = createForm.querySelector("[data-ws-passkey-password]");
      createForm.querySelector("[data-ws-passkey-error]").hidden = true;
      button.disabled = true;
      try {
        const res = await fetch(createForm.dataset.wsPasskeyCreate, {
          method: "POST",
          headers: { Accept: "application/json", "X-CSRF-Token": createForm.elements.csrf_token.value },
          body: new URLSearchParams({ current_password: password.value }),
        });
        const reply = await res.json().catch(() => ({}));
        if (!reply.ok) throw Object.assign(new Error(), { friendly: reply.error || "Something went wrong. Please reload the page and try again." });
        const o = reply.options;
        const c = await navigator.credentials.create({ publicKey: {
          challenge: toBytes(o.challenge),
          rp: { id: o.rpId, name: o.rpName },
          user: { id: toBytes(o.userId), name: o.userName, displayName: o.userName },
          pubKeyCredParams: [{ type: "public-key", alg: -7 }, { type: "public-key", alg: -257 }],
          authenticatorSelection: { residentKey: "required", requireResidentKey: true, userVerification: "required" },
          excludeCredentials: ids(o.exclude),
          attestation: "none",
        } });
        createForm.elements.client_data.value = toText(c.response.clientDataJSON);
        createForm.elements.attestation.value = toText(c.response.attestationObject);
        createForm.submit();
      } catch (e) {
        problem(createForm, e);
        button.disabled = false;
      }
    });
  }
})();
