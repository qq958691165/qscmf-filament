#!/usr/bin/env python3
"""Regression tests for resources/scripts/agent-connect.py (stdlib only).

Run from the package root:
    python3 -m unittest discover -s tests/py -p 'test_*.py' -v
or:
    python3 tests/py/test_agent_connect.py

The tests start a throwaway HTTP mock on 127.0.0.1 and run the real script as a
subprocess, so the default double-RPC path (cmf_authenticate + cmf_list_tools)
and the --schema / --call single-RPC paths are exercised end to end.
"""
from __future__ import annotations

import json
import os
import stat
import subprocess
import sys
import tempfile
import threading
import time
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from typing import Any
from urllib.parse import urlparse

PACKAGE_ROOT = Path(__file__).resolve().parents[2]
SCRIPT = PACKAGE_ROOT / "resources" / "scripts" / "agent-connect.py"
DEVICE_GRANT = "urn:ietf:params:oauth:grant-type:device_code"


class MockState:
    def __init__(self) -> None:
        self.valid_access: set[str] = set()
        self.forbidden_access: set[str] = set()
        self.valid_refresh: dict[str, dict[str, str]] = {}
        self.pending_devices: dict[str, str] = {}
        self.registrations: list[str] = []
        self.device_codes: list[str] = []
        self.refresh_attempts: list[str] = []
        self.device_token_attempts: list[str] = []
        self.issued: list[tuple[str, str, str]] = []
        self.calls: list[tuple[str, str, dict[str, Any]]] = []
        self.sequence = 0

    def next_pair(self, client_id: str) -> tuple[str, str]:
        self.sequence += 1
        access = f"access-token-{self.sequence}"
        refresh = f"refresh-token-{self.sequence}"
        self.valid_access.add(access)
        self.valid_refresh[refresh] = {"client_id": client_id}
        self.issued.append((client_id, access, refresh))
        return access, refresh


class Handler(BaseHTTPRequestHandler):
    server: "MockServer"

    def log_message(self, format: str, *args: Any) -> None:  # noqa: A002
        return

    def _body(self) -> dict[str, Any]:
        length = int(self.headers.get("Content-Length") or 0)
        if not length:
            return {}
        raw = self.rfile.read(length).decode("utf-8")
        return json.loads(raw) if raw else {}

    def _json(self, payload: dict[str, Any], status: int = 200) -> None:
        data = json.dumps(payload).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def do_GET(self) -> None:  # noqa: N802
        path = urlparse(self.path).path
        base = self.server.base_url
        if path == "/.well-known/oauth-authorization-server":
            self._json({
                "issuer": base,
                "device_authorization_endpoint": base + "/oauth/device/code",
                "token_endpoint": base + "/oauth/token",
                "registration_endpoint": base + "/oauth/register",
            })
            return
        if path == "/.well-known/oauth-protected-resource":
            self._json({"resource": base + "/mcp", "authorization_servers": [base]})
            return
        self._json({"error": "not_found"}, 404)

    def do_POST(self) -> None:  # noqa: N802
        path = urlparse(self.path).path
        state = self.server.state
        body = self._body()

        if path == "/oauth/register":
            state.sequence += 1
            client_id = f"client-{len(state.registrations) + 1}"
            state.registrations.append(client_id)
            self._json({"client_id": client_id, "grant_types": body.get("grant_types", [])}, 201)
            return

        if path == "/oauth/device/code":
            client_id = str(body.get("client_id") or "")
            device_code = f"device-{len(state.device_codes) + 1}"
            state.device_codes.append(device_code)
            state.pending_devices[device_code] = client_id
            self._json({
                "device_code": device_code,
                "user_code": "ABCD-EFGH",
                "verification_uri_complete": self.server.base_url + "/oauth/device?user_code=ABCD-EFGH",
                "interval": 1,
                "expires_in": 60,
            })
            return

        if path == "/oauth/token":
            grant = body.get("grant_type")
            client_id = str(body.get("client_id") or "")
            if grant == DEVICE_GRANT:
                device_code = str(body.get("device_code") or "")
                state.device_token_attempts.append(device_code)
                if device_code not in state.pending_devices:
                    self._json({"error": "expired_token"}, 400)
                    return
                access, refresh = state.next_pair(client_id)
                self._json({
                    "access_token": access,
                    "refresh_token": refresh,
                    "token_type": "Bearer",
                    "expires_in": 3600,
                    "scope": "read write offline_access",
                })
                return
            if grant == "refresh_token":
                presented = str(body.get("refresh_token") or "")
                state.refresh_attempts.append(presented)
                entry = state.valid_refresh.get(presented)
                if entry is None or entry.get("client_id") != client_id:
                    self._json({"error": "invalid_grant"}, 400)
                    return
                # Rotate: the presented refresh token is single-use.
                del state.valid_refresh[presented]
                state.sequence += 1
                access = f"access-token-{state.sequence}"
                refresh = f"refresh-token-{state.sequence}"
                state.valid_access.add(access)
                state.valid_refresh[refresh] = {"client_id": client_id}
                state.issued.append((client_id, access, refresh))
                self._json({
                    "access_token": access,
                    "refresh_token": refresh,
                    "token_type": "Bearer",
                    "expires_in": 3600,
                    "scope": "read write offline_access",
                })
                return
            self._json({"error": "unsupported_grant_type"}, 400)
            return

        if path == "/mcp":
            header = self.headers.get("Authorization") or ""
            token = header[len("Bearer "):] if header.startswith("Bearer ") else ""
            if token in state.forbidden_access:
                self._json({"error": "insufficient_permissions"}, 403)
                return
            if token not in state.valid_access:
                self._json({"error": "invalid_token"}, 401)
                return
            params = body.get("params") or {}
            name = str(params.get("name") or "")
            arguments = params.get("arguments") or {}
            state.calls.append((name, token, arguments))
            if name == "cmf_authenticate":
                text = "AUTH_OK"
            elif name == "cmf_list_tools":
                text = "TOOLS_OK"
            elif name == "cmf_get_tool_schema":
                text = "SCHEMA:" + str(arguments.get("tool_name") or "")
            elif name == "cmf_call_tool":
                text = "CALL:" + str(arguments.get("tool_name") or "")
            else:
                self._json({"jsonrpc": "2.0", "id": 1, "error": {"code": -32601, "message": "unknown"}}, 200)
                return
            self._json({
                "jsonrpc": "2.0",
                "id": 1,
                "result": {"content": [{"type": "text", "text": text}]},
            })
            return

        self._json({"error": "not_found"}, 404)


class MockServer(ThreadingHTTPServer):
    daemon_threads = True

    def __init__(self) -> None:
        super().__init__(("127.0.0.1", 0), Handler)
        self.state = MockState()
        host, port = self.server_address[:2]
        self.base_url = f"http://{host}:{port}"


class AgentConnectScriptTest(unittest.TestCase):
    def setUp(self) -> None:
        self.server = MockServer()
        self.thread = threading.Thread(target=self.server.serve_forever, daemon=True)
        self.thread.start()
        self.state = self.server.state
        self.tmp = tempfile.TemporaryDirectory(prefix="cmf-agent-connect-test-")
        self.creds_path = Path(self.tmp.name) / "credentials.json"

    def tearDown(self) -> None:
        self.server.shutdown()
        self.server.server_close()
        self.thread.join(timeout=5)
        self.tmp.cleanup()

    def write_credentials(self, *, client_id: str, access: str, refresh: str | None, expires_in: int = 3600) -> None:
        payload = {
            "base_url": self.server.base_url,
            "client_id": client_id,
            "access_token": access,
            "refresh_token": refresh,
            "expires_at": time.time() + expires_in,
        }
        self.creds_path.write_text(json.dumps(payload), encoding="utf-8")
        os.chmod(self.creds_path, stat.S_IRUSR | stat.S_IWUSR)

    def read_credentials(self) -> dict[str, Any]:
        return json.loads(self.creds_path.read_text(encoding="utf-8"))

    def run_script(self, *extra: str) -> subprocess.CompletedProcess[str]:
        return subprocess.run(
            [
                sys.executable,
                str(SCRIPT),
                "--base-url",
                self.server.base_url,
                "--credentials",
                str(self.creds_path),
                *extra,
            ],
            cwd=self.tmp.name,
            capture_output=True,
            text=True,
            timeout=30,
            check=False,
        )

    def assert_no_tokens_leaked(self, result: subprocess.CompletedProcess[str]) -> None:
        output = (result.stdout or "") + (result.stderr or "")
        secrets = [access for _, access, _ in self.state.issued]
        secrets += [refresh for _, _, refresh in self.state.issued]
        secrets += ["access-old", "refresh-old", "access-fresh", "refresh-fresh", "access-forbidden"]
        for secret in secrets:
            self.assertNotIn(secret, output, "token leaked to script output")

    def test_default_double_rpc_silently_refreshes_once_and_reuses_new_credentials(self) -> None:
        self.state.valid_access.add("access-fresh")
        self.state.valid_refresh["refresh-old"] = {"client_id": "client-existing"}
        self.write_credentials(client_id="client-existing", access="access-old", refresh="refresh-old")

        result = self.run_script()

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn("AUTH_OK", result.stdout)
        self.assertIn("TOOLS_OK", result.stdout)
        self.assertNotIn("Open this URL in your browser", result.stdout)
        self.assertEqual(["refresh-old"], self.state.refresh_attempts, "one refresh with the old token only")
        self.assertEqual([], self.state.registrations, "no new client registered")
        self.assertEqual([], self.state.device_codes, "no device authorization started")
        new_access = self.read_credentials()["access_token"]
        new_refresh = self.read_credentials()["refresh_token"]
        self.assertEqual(2, len(self.state.calls))
        self.assertEqual(
            [("cmf_authenticate", new_access), ("cmf_list_tools", new_access)],
            [(name, token) for name, token, _ in self.state.calls],
            "both RPCs use the rotated access token",
        )
        self.assertEqual(new_access, self.state.issued[0][1])
        self.assertEqual(new_refresh, self.state.issued[0][2])
        self.assertIn(new_refresh, self.state.valid_refresh)
        self.assertNotIn("refresh-old", self.state.valid_refresh, "old refresh token was consumed once")
        saved = self.read_credentials()
        self.assertEqual(new_access, saved["access_token"])
        self.assertEqual(new_refresh, saved["refresh_token"])
        self.assertEqual(0o600, stat.S_IMODE(self.creds_path.stat().st_mode))
        self.assert_no_tokens_leaked(result)

    def test_default_double_rpc_revoked_chain_reauthorizes_only_once(self) -> None:
        self.write_credentials(client_id="client-old", access="access-old", refresh="refresh-old")

        result = self.run_script()

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(["refresh-old"], self.state.refresh_attempts, "failed refresh tried once")
        self.assertEqual(1, len(self.state.registrations), "exactly one new OAuth client")
        self.assertEqual(1, len(self.state.device_codes), "exactly one device code")
        self.assertEqual(1, len(self.state.device_token_attempts), "exactly one device token poll")
        self.assertEqual(1, result.stdout.count("Open this URL in your browser"))
        self.assertEqual(1, result.stdout.count("Confirmation code:"))
        self.assertIn("AUTH_OK", result.stdout)
        self.assertIn("TOOLS_OK", result.stdout)
        saved = self.read_credentials()
        new_client = self.state.registrations[0]
        new_access, new_refresh = self.state.issued[-1][1], self.state.issued[-1][2]
        self.assertEqual(new_client, saved["client_id"])
        self.assertEqual(new_access, saved["access_token"])
        self.assertEqual(new_refresh, saved["refresh_token"])
        self.assertEqual(2, len(self.state.calls))
        self.assertEqual(
            [("cmf_authenticate", new_access), ("cmf_list_tools", new_access)],
            [(name, token) for name, token, _ in self.state.calls],
            "the second RPC uses the freshly authorized credential",
        )
        self.assertEqual(0o600, stat.S_IMODE(self.creds_path.stat().st_mode))
        self.assert_no_tokens_leaked(result)

    def test_http_403_fails_immediately_without_refresh_or_reauth(self) -> None:
        self.state.forbidden_access.add("access-forbidden")
        self.state.valid_refresh["refresh-old"] = {"client_id": "client-existing"}
        self.write_credentials(client_id="client-existing", access="access-forbidden", refresh="refresh-old")
        before = self.creds_path.read_text(encoding="utf-8")

        result = self.run_script()

        self.assertNotEqual(0, result.returncode)
        self.assertIn("HTTP 403", (result.stdout or "") + (result.stderr or ""))
        self.assertEqual([], self.state.refresh_attempts)
        self.assertEqual([], self.state.registrations)
        self.assertEqual([], self.state.device_codes)
        self.assertEqual([], self.state.calls)
        self.assertEqual(before, self.creds_path.read_text(encoding="utf-8"))
        self.assert_no_tokens_leaked(result)

    def test_fresh_credentials_make_both_rpcs_without_refresh(self) -> None:
        self.state.valid_access.add("access-fresh")
        self.state.valid_refresh["refresh-fresh"] = {"client_id": "client-fresh"}
        self.write_credentials(client_id="client-fresh", access="access-fresh", refresh="refresh-fresh")

        result = self.run_script()

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn("AUTH_OK", result.stdout)
        self.assertIn("TOOLS_OK", result.stdout)
        self.assertEqual([], self.state.refresh_attempts)
        self.assertEqual([], self.state.registrations)
        self.assertEqual([], self.state.device_codes)
        self.assertEqual(
            [("cmf_authenticate", "access-fresh"), ("cmf_list_tools", "access-fresh")],
            [(name, token) for name, token, _ in self.state.calls],
        )
        self.assert_no_tokens_leaked(result)

    def test_schema_and_call_single_rpc_paths_work_fresh_and_after_refresh(self) -> None:
        self.state.valid_access.add("access-fresh")
        self.write_credentials(client_id="client-fresh", access="access-fresh", refresh="refresh-fresh")

        schema = self.run_script("--schema", "demo_tool")
        self.assertEqual(0, schema.returncode, schema.stderr)
        self.assertIn("SCHEMA:demo_tool", schema.stdout)
        self.assertEqual([("cmf_get_tool_schema", "access-fresh")], [(n, t) for n, t, _ in self.state.calls])

        self.state.calls.clear()
        call = self.run_script("--call", "demo_tool", "--arguments", '{"x": 1}')
        self.assertEqual(0, call.returncode, call.stderr)
        self.assertIn("CALL:demo_tool", call.stdout)
        self.assertEqual([("cmf_call_tool", "access-fresh")], [(n, t) for n, t, _ in self.state.calls])
        self.assertEqual({"tool_name": "demo_tool", "arguments": {"x": 1}}, self.state.calls[0][2])
        self.assertEqual([], self.state.refresh_attempts)
        self.assert_no_tokens_leaked(schema)
        self.assert_no_tokens_leaked(call)

        # Same single-RPC paths when the access token is expired server-side but refresh is valid.
        self.state.calls.clear()
        self.state.valid_refresh["refresh-old"] = {"client_id": "client-existing"}
        self.write_credentials(client_id="client-existing", access="access-old", refresh="refresh-old")

        schema_after = self.run_script("--schema", "demo_tool")
        self.assertEqual(0, schema_after.returncode, schema_after.stderr)
        self.assertEqual(["refresh-old"], self.state.refresh_attempts)
        new_access = self.read_credentials()["access_token"]
        self.assertEqual([("cmf_get_tool_schema", new_access)], [(n, t) for n, t, _ in self.state.calls])

        self.state.calls.clear()
        self.state.refresh_attempts.clear()
        self.state.valid_refresh["refresh-old"] = {"client_id": "client-existing"}
        self.write_credentials(client_id="client-existing", access="access-old", refresh="refresh-old")
        call_after = self.run_script("--call", "demo_tool", "--arguments", "{}")
        self.assertEqual(0, call_after.returncode, call_after.stderr)
        self.assertEqual(["refresh-old"], self.state.refresh_attempts)
        new_access = self.read_credentials()["access_token"]
        self.assertEqual([("cmf_call_tool", new_access)], [(n, t) for n, t, _ in self.state.calls])
        self.assert_no_tokens_leaked(schema_after)
        self.assert_no_tokens_leaked(call_after)


if __name__ == "__main__":
    unittest.main(verbosity=2)
