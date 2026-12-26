"""Synthetic browser checks against built bundles; no backend or provider calls.

Run after npm run build with a loopback static server at CLAIRE_TEST_URL
(default http://127.0.0.1:4179), e.g. the webapp-testing with_server.py helper.
Requires Playwright Python and Chromium; artifacts stay under /tmp/kilo.
"""

import json
import os
import time
from pathlib import Path
from urllib.parse import urlparse

from playwright.sync_api import expect, sync_playwright


BASE = os.environ.get("CLAIRE_TEST_URL", "http://127.0.0.1:4179").rstrip("/")
assert urlparse(BASE).hostname in {"127.0.0.1", "localhost"}
ROOT = Path(__file__).resolve().parent.parent
MANIFEST = json.loads((ROOT / "public/build/.vite/manifest.json").read_text())
CSS = MANIFEST["frontend/main.ts"]["css"][0]
ARTIFACTS = Path("/tmp/kilo/claire-browser-artifacts")
ARTIFACTS.mkdir(exist_ok=True)

INIT = """
const token = 'header.' + btoa(JSON.stringify({aud: 'session', exp: Date.now()/1000+3600})) + '.signature';
sessionStorage.setItem('claire.session.v2', JSON.stringify({token}));
window.streams = [];
window.EventSource = class {
  listeners = new Map();
  constructor() { window.streams.push(this); }
  addEventListener(type, fn) { this.listeners.set(type, fn); }
  close() { this.closed = true; }
};
window.emit = (type, payload) => window.streams.at(-1).listeners.get(type)?.({data: JSON.stringify(payload)});
"""


def message(identity, text, sent=False):
    return {"id": identity, "message": text, "sent": sent,
            "time": "2026-09-30T10:00:00Z", "files": [], "toolsCall": []}


def run_case(browser, mode, viewport):
    print(f"RUN {mode} {viewport}", flush=True)
    context = browser.new_context(viewport=viewport)
    context.add_init_script(INIT)
    page = context.new_page()
    errors = []
    page.on("pageerror", lambda error: errors.append(str(error)))
    requests = []
    writes = []
    addons = [{"id": "42", "slug": "coach", "family": "brain", "active": True, "version": 2,
               "definition": {"name": "Coach", "instruction": "Aider", "welcomes": ["Bonjour"]}}]
    deadline = int(time.time()) + 3600
    config = {
        "mode": mode, "baseUrl": BASE, "acceptedExt": ".txt", "threadId": "thread-1", "sessionId": "session-1",
        "brainInfo": {"name": "Coach", "description": "Assistant", "avatar": "",
                      "theme": {"preset": "cyberpunk", "tokens": {}, "variants": {}}},
        "currentBrain": "coach", "brains": [], "comfyuiEnabled": False, "workflows": [], "currentWorkflow": "",
        "longTermMemoryEnabled": False, "audioAvailable": False, "audioEnabled": False,
        "audioAutoGenerate": False, "audioDictationMode": "review", "audioVoice": "", "audioVoices": [],
        "audioTranscriptionModel": "", "audioSpeechModel": "", "audioMaxRecordingSeconds": 60,
        "user": None, "refreshBeforeExpire": 120, "refreshMinInterval": 30,
        "stopAvailable": True, "semanticMemoryAvailable": True, "semanticMemoryEnabled": False,
        "admin": False, "adminSubject": "person-1", "adminExpiresAt": None,
    }

    config["brains"] = [{**config["brainInfo"], "slug": "coach", "type": "agent"}]

    def route_request(route):
        request = route.request
        url = urlparse(request.url)
        assert url.netloc == urlparse(BASE).netloc, "Unexpected external request"
        path = url.path
        if path.startswith("/public/"):
            asset = (ROOT / path.lstrip("/")).resolve()
            assert asset.is_relative_to(ROOT / "public")
            route.fulfill(path=asset, content_type="text/css" if asset.suffix == ".css" else "text/javascript")
        elif path == "/image/background.png":
            route.fulfill(status=204)
        elif path in {"/synthetic", "/auth/sso"}:
            if mode == "normal":
                data = {"page": "app", "baseUrl": BASE}
                if path == "/auth/sso":
                    assert url.query == "reauth=1"
                    config.update(admin=True, adminExpiresAt=deadline - 3000)
                    data.update(page="callback", sessionToken="renewed", redirectUrl="/synthetic")
                body = (f'<link rel="stylesheet" href="/public/build/{CSS}">'
                        '<div id="claire-vue-app"></div>'
                        '<script id="claire-page-data" type="application/json">'
                        + json.dumps(data)
                        + '</script><script type="module" src="/public/build/js/app.js"></script>')
            else:
                body = ('<div id="host">Host page</div><script src="/public/js/embed.js"></script>'
                        '<script>window.claireEmbed({baseUrl: location.origin, sessionToken: "widget"});</script>')
            route.fulfill(content_type="text/html", body='<meta name="viewport" content="width=device-width, initial-scale=1"><meta charset="utf-8">' + body)
        elif path in {"/", "/embed"}:
            route.fulfill(json=config)
        elif path == "/auth/status":
            headers = {"X-Claire-Admin-Check": "1"} if mode == "normal" and not config["admin"] else {}
            route.fulfill(headers=headers, json={"authenticated": True, "transport": "header", "idleExpiresAt": deadline,
                                "absoluteExpiresAt": deadline, "tokenExpiresAt": deadline, "tokenRefreshAt": deadline-60})
        elif path == "/auth/admin-check":
            assert mode == "normal" and request.method == "POST" and request.headers.get("x-claire-auth")
            config.update(admin=True, adminExpiresAt=deadline - 3000)
            route.fulfill(status=204)
        elif path == '/image/icon-192.png':
            route.fulfill(path=ROOT / 'public/image/icon-192.png')
        elif path == "/admin/themes":
            route.fulfill(json={"themes": [
                {"id": slug, "slug": slug, "active": True, "version": 1, "usages": [],
                 "definition": {"tokens": {"--claire-accent": "#008899"}, "variants": {}}}
                for slug in ("cyberpunk", "neon")]})
        elif path == "/admin/addons":
            assert mode == "normal" and request.method == "GET"
            route.fulfill(json={"addons": addons, "themes": ["cyberpunk", "neon"]})
        elif path == "/admin/addons/42":
            writes.append((request.method, request.post_data_json))
            if len(writes) == 1:
                route.fulfill(status=403, json={"error": "forbidden"})
            elif request.method == "PUT":
                addons[0].update(version=3, definition=request.post_data_json["definition"])
                config["brains"][0]["type"] = addons[0]["definition"]["type"]
                route.fulfill(json=addons[0])
            else:
                addons.clear()
                config.update(brains=[], brainUnavailable=True)
                route.fulfill(json={})
        elif path == "/auth/resource-token":
            route.fulfill(json={"token": "synthetic", "expiresAt": 9999999999})
        elif path == "/brain/stop":
            requests.append((path, request.post_data_json))
            route.fulfill(json={"status": "running"})
        elif path == "/config/semantic-memory":
            requests.append((path, request.post_data_json))
            route.fulfill(status=204)
        elif path == "/config/semantic-memory/clear":
            requests.append((path, None))
            route.fulfill(status=204)
        elif path.endswith("/count"):
            route.fulfill(body="0")
        else:
            raise AssertionError(f"Unexpected backend request: {path}")

    page.route("**/*", route_request)
    page.goto(BASE + "/synthetic")
    page.wait_for_load_state("networkidle")
    try:
        page.wait_for_function("window.streams.length === 1")
    except Exception:
        print({"errors": errors, "body": page.locator("body").inner_text()}, flush=True)
        raise
    if mode == "embed":
        assert page.locator("claire-chat-widget").evaluate("el => !!el.shadowRoot")
        page.get_by_role("button", name="Ouvrir la conversation avec Coach").click()

    def emit(kind, payload):
        page.evaluate("([kind, payload]) => window.emit(kind, payload)", [kind, payload])

    emit("chat.snapshot", {"responding": True, "activeMessageId": "welcome", "messages": []})
    expect(page.get_by_role("button", name="Arrêter la génération")).to_have_count(0)
    emit("chat.snapshot", {"responding": True, "activeMessageId": "generation-1", "submissionId": "submission-1",
                           "generationStatus": "running", "messages": [message("user-1", "Question", True), message("generation-1", "Réponse partielle")]})
    expect(page.get_by_role("button", name="Envoyer", exact=True)).to_have_count(0)
    expect(page.locator('.claire-chat-input__actions button[aria-label="Arrêter la génération"]')).to_be_visible()
    page.get_by_role("button", name="Arrêter la génération").focus()
    page.keyboard.press("Enter")
    expect(page.get_by_role("button", name="Arrêt demandé", exact=True)).to_be_disabled()
    expect(page.get_by_role("textbox", name="Votre message")).to_be_disabled()
    page.screenshot(path=str(ARTIFACTS / f"{mode}-{viewport['width']}-pending.png"))
    assert requests == [("/brain/stop", {"threadId": "thread-1", "generationId": "generation-1"})]
    if mode == "embed":
        page.get_by_role("button", name="Réduire la conversation avec Coach").click()
        page.get_by_role("button", name="Ouvrir la conversation avec Coach").click()
        assert len(requests) == 1
    emit("chat.assistant.stopped", {"messageId": "generation-1", "submissionId": "submission-1",
                                    "turnStatus": "stopped", "generationStatus": "stopped"})
    expect(page.get_by_role("textbox", name="Votre message")).to_be_enabled()
    expect(page.get_by_text("Réponse partielle", exact=True)).to_be_visible()
    expect(page.get_by_role("button", name="Envoyer", exact=True)).to_be_visible()

    # Reload uses only the durable snapshot, not prior in-memory stop state.
    page.reload(wait_until="networkidle")
    page.wait_for_function("window.streams.length === 1")
    emit("chat.snapshot", {"responding": False, "activeMessageId": None, "generationMessageId": "generation-1",
                           "submissionId": "submission-1", "turnStatus": "stopped", "generationStatus": "stopped",
                           "messages": [message("user-1", "Question", True), message("generation-1", "Réponse partielle")]})
    if mode == "embed":
        page.get_by_role("button", name="Ouvrir la conversation avec Coach").click()
    expect(page.get_by_role("textbox", name="Votre message")).to_be_enabled()
    expect(page.get_by_text("Réponse partielle", exact=True)).to_be_visible()
    page.get_by_role("button", name="Préférences" if mode == "embed" else "Ouvrir le menu", exact=True).click()
    selector = page.locator("#claire-brain-selector")
    expect(selector.locator('option[value="coach"]')).to_have_text("Coach")
    preference = page.get_by_role("switch", name="Mémoire sémantique", exact=True)
    expect(preference).not_to_be_checked()
    preference.click()
    expect(preference).to_be_checked()
    preference.click()
    expect(preference).not_to_be_checked()
    page.get_by_role("button", name="Effacer la mémoire sémantique", exact=True).click()
    expect(page.get_by_role("dialog")).to_contain_text("profil textuel et les conversations restent inchangés")
    page.get_by_role("button", name="Effacer", exact=True).click()
    expect(page.locator(".claire-modal")).to_have_count(0)
    assert requests[1:] == [("/config/semantic-memory", {"enabled": True}),
                            ("/config/semantic-memory", {"enabled": False}),
                            ("/config/semantic-memory/clear", None)]
    page.screenshot(path=str(ARTIFACTS / f"{mode}-{viewport['width']}-preferences.png"))
    admin = page.get_by_text("Administration des addons", exact=True)
    verify = page.get_by_role("link", name="Vérifier mes droits administrateur")
    expect(verify).to_have_count(0)
    if mode == "embed":
        expect(admin).to_have_count(0)
    else:
        admin.click()
        editor = page.locator("dialog.addon-admin")
        create_workflow = editor.get_by_role("button", name="Créer un workflow")
        expect(create_workflow).to_be_visible()
        assert editor.evaluate("el => el.scrollWidth <= el.clientWidth")
        thumbnail = editor.locator('.theme-thumb').first
        expect(thumbnail).to_be_visible()
        assert thumbnail.evaluate('el => el.offsetHeight < el.offsetWidth && el.scrollWidth <= el.clientWidth')
        page.screenshot(path=str(ARTIFACTS / f"catalog-{viewport['width']}.png"))
        editor.get_by_role("button", name="Modifier neon").click()
        preview = editor.locator(".theme-preview-frame")
        for view in ("Chat", "Widget"):
            editor.get_by_role("button", name=view, exact=True).click()
            sent = preview.locator('[data-group="sent"]')
            expect(sent).to_be_visible()
            if view == "Chat":
                assert preview.locator('.claire-app > .claire-chat-panel').evaluate('''panel => {
                    const chat = panel.getBoundingClientRect()
                    const frame = panel.parentElement.getBoundingClientRect()
                    return chat.left > frame.left && chat.right < frame.right
                        && chat.top > frame.top && chat.bottom < frame.bottom
                }''')
            assert editor.evaluate('el => el.scrollWidth <= el.clientWidth')
            page.screenshot(path=str(ARTIFACTS / f"theme-{view}-{viewport['width']}.png"))
            sent.click()
            expect(editor.locator(":focus")).to_contain_text("Messages envoyés")
        cancel = editor.get_by_role("button", name="Annuler", exact=True)
        cancel.click()
        create_workflow.click()
        expect(editor.locator('[name=workflow]')).to_be_visible()
        assert editor.evaluate("el => el.scrollWidth <= el.clientWidth")
        cancel.click()
        editor.get_by_role("button", name="Créer un assistant").click()
        assistant_type = editor.locator('[name=type]')
        expect(assistant_type).to_have_value("agent")
        expect(editor).to_contain_text("Choisit les outils")
        cancel.click()
        editor.get_by_role("button", name="Coach coach Assistant polyvalent Actif").click()
        assistant_type.select_option("rag")
        expect(editor).to_contain_text("documents actifs de l’utilisateur")
        page.screenshot(path=str(ARTIFACTS / f"agent-{viewport['width']}.png"))
        assert editor.evaluate("el => el.scrollWidth <= el.clientWidth")
        editor.locator('[name=theme]').select_option('neon')
        editor.locator('[name=instruction]').fill("## Brouillon")
        editor.locator('[name=welcome-0]').fill("**Bonjour**")
        for button in editor.locator('.markdown-field button').all():
            button.click()
        expect(editor.locator('.preview h2')).to_have_text('Brouillon')
        expect(editor.locator('.preview strong')).to_have_text('Bonjour')
        assert editor.evaluate('el => el.scrollWidth <= el.clientWidth')
        save = editor.get_by_role("button", name="Enregistrer")
        save.click()
        editor.get_by_text("Se reconnecter via SSO").click()
        expect(editor.locator('[name=instruction]')).to_have_value("## Brouillon")
        expect(editor.locator('[name=theme]')).to_have_value('neon')
        expect(assistant_type).to_have_value("rag")
        assert len(writes) == 1 and writes[0][0] == "PUT" and writes[0][1]["version"] == 2
        assert writes[0][1]["definition"]["type"] == "rag"
        save.click()
        expect(selector.locator('option[value="coach"]')).to_have_text("Coach")
        editor.get_by_role("button", name="Coach coach Assistant documentaire Actif").click()
        expect(assistant_type).to_have_value("rag")
        remove = editor.locator('footer').get_by_role('button', name='Supprimer', exact=True)
        remove.click()
        confirmation = editor.get_by_role('dialog', name='Supprimer cet assistant ?')
        field = confirmation.locator('[name=confirm]')
        expect(field).to_be_focused()
        delete = confirmation.get_by_text("Supprimer définitivement")
        field.fill('Coach')
        expect(delete).to_be_disabled()
        page.keyboard.press('Escape')
        expect(confirmation).not_to_be_visible()
        expect(remove).to_be_focused()
        remove.click()
        expect(field).to_have_value('')
        field.fill("coach")
        delete.scroll_into_view_if_needed()
        page.screenshot(path=str(ARTIFACTS / f"admin-{viewport['width']}.png"))
        delete.click()
        expect(editor).to_contain_text("suppression effectuée")
        assert writes[1:] == [writes[0], ("DELETE", {"version": 3, "confirm": "coach"})]
        editor.get_by_role("button", name="Fermer l’administration").click()
        expect(selector).to_be_disabled()
        expect(page.get_by_text("Aucun assistant actif pour le moment.")).to_be_visible()
        expect(page.get_by_role("textbox", name="Votre message")).to_be_disabled()
    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
    assert not errors, errors
    context.close()
    print(f"PASS {mode} {viewport['width']}x{viewport['height']}")


with sync_playwright() as playwright:
    browser = playwright.chromium.launch(headless=True)
    try:
        for mode in ("normal", "embed"):
            for viewport in ({"width": 1440, "height": 1000}, {"width": 390, "height": 844}):
                run_case(browser, mode, viewport)
    finally:
        browser.close()
