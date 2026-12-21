#!/usr/bin/env python3
"""Official CMF MCP device-authorization integration example.

Python 3.10+ standard library only. Nothing listens on a localhost port: the
script starts a device authorization, prints only the confirmation address and
code, polls until the user approves, then stores the credential with
owner-only permissions.

Never print a password, cookie or credential to chat. Tokens are written to
the credentials file and sent only to the CMF site the script was pointed at.
"""
from __future__ import annotations

import argparse
import json
import os
import stat
import sys
import time
import urllib.error
import urllib.request
from pathlib import Path
from typing import Any

DEVICE_GRANT = "urn:ietf:params:oauth:grant-type:device_code"


def request_json(
    url: str,
    method: str = "GET",
    data: dict[str, Any] | None = None,
    headers: dict[str, str] | None = None,
    timeout: int = 20,
) -> dict[str, Any]:
    """Send one JSON request. HTTP errors come back as a payload with _status."""
    body = None if data is None else json.dumps(data).encode("utf-8")
    all_headers = {"Accept": "application/json"}
    if body is not None:
        all_headers["Content-Type"] = "application/json"
    all_headers.update(headers or {})
    request = urllib.request.Request(url, data=body, method=method, headers=all_headers)
    try:
        with urllib.request.urlopen(request, timeout=timeout) as response:
            raw = response.read().decode("utf-8")
            return json.loads(raw) if raw else {}
    except urllib.error.HTTPError as error:
        raw = error.read().decode("utf-8", "replace")
        try:
            payload = json.loads(raw) if raw else {}
        except json.JSONDecodeError:
            payload = {"message": raw[:200]}
        payload["_status"] = error.code
        return payload


def discover(base: str) -> dict[str, str]:
    """Read the endpoints the server publishes; never guess a URL."""
    metadata = request_json(base + "/.well-known/oauth-authorization-server")
    resource = request_json(base + "/.well-known/oauth-protected-resource")
    device_endpoint = str(metadata.get("device_authorization_endpoint") or "")
    token_endpoint = str(metadata.get("token_endpoint") or "")
    mcp_url = str(resource.get("resource") or "")
    if not device_endpoint or not token_endpoint or not mcp_url:
        raise RuntimeError(
            "This CMF site does not publish its OAuth endpoints. Open the public "
            "guide, confirm agent access is enabled, then try again."
        )
    return {
        "device_authorization_endpoint": device_endpoint,
        "token_endpoint": token_endpoint,
        "registration_endpoint": str(metadata.get("registration_endpoint") or ""),
        "mcp_url": mcp_url,
    }


def save_credentials(path: Path, credentials: dict[str, Any]) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    descriptor = os.open(
        str(path),
        os.O_WRONLY | os.O_CREAT | os.O_TRUNC,
        stat.S_IRUSR | stat.S_IWUSR,
    )
    with os.fdopen(descriptor, "w", encoding="utf-8") as handle:
        json.dump(credentials, handle, indent=2)
        handle.write("\n")
    os.chmod(path, stat.S_IRUSR | stat.S_IWUSR)


def load_credentials(path: Path) -> dict[str, Any] | None:
    if not path.exists():
        return None
    with path.open("r", encoding="utf-8") as handle:
        return json.load(handle)


def register_client(endpoints: dict[str, str]) -> str:
    """Register one public client: no secret, no redirect, device grant only."""
    if not endpoints["registration_endpoint"]:
        raise RuntimeError(
            "This CMF site does not accept client registration; ask an administrator "
            "to register a public client for this script."
        )
    client = request_json(endpoints["registration_endpoint"], "POST", {
        "client_name": "CMF official MCP script",
        "redirect_uris": [],
        "grant_types": [DEVICE_GRANT, "refresh_token"],
        "token_endpoint_auth_method": "none",
        "response_types": [],
    })
    if not client.get("client_id"):
        raise RuntimeError("Could not register a public client: " + str(client.get("error", client)))
    return str(client["client_id"])


def save_tokens(path: Path, client_id: str, result: dict[str, Any], base: str) -> dict[str, Any]:
    credentials = {
        "base_url": base,
        "client_id": client_id,
        "access_token": result["access_token"],
        "refresh_token": result.get("refresh_token"),
        "expires_at": time.time() + int(result.get("expires_in", 3600)),
    }
    save_credentials(path, credentials)
    return credentials


def refresh(path: Path, credentials: dict[str, Any], endpoints: dict[str, str]) -> dict[str, Any] | None:
    if not credentials.get("refresh_token"):
        return None
    result = request_json(endpoints["token_endpoint"], "POST", {
        "grant_type": "refresh_token",
        "client_id": credentials["client_id"],
        "refresh_token": credentials["refresh_token"],
    })
    if result.get("access_token"):
        return save_tokens(path, credentials["client_id"], result, credentials["base_url"])
    return None


def authorize(base: str, path: Path, endpoints: dict[str, str]) -> dict[str, Any]:
    """Device authorization (RFC 8628): start, show URL and code, poll."""
    client_id = register_client(endpoints)
    started = request_json(endpoints["device_authorization_endpoint"], "POST", {
        "client_id": client_id,
        "grant_types": [DEVICE_GRANT],
        "scope": "read write offline_access",
    })
    if not started.get("device_code"):
        raise RuntimeError(
            "Could not start device authorization: " + str(started.get("error", started))
        )

    # Only the URL and the short confirmation code are printed. The device code
    # stays in memory and is sent solely to the discovered token endpoint.
    print("Open this URL in your browser and approve the request:")
    print(started.get("verification_uri_complete") or started.get("verification_uri"))
    print("Confirmation code: " + str(started.get("user_code")))
    print("Do not enter a password here. Waiting for approval...")

    interval = max(1, int(started.get("interval", 5)))
    deadline = time.time() + int(started.get("expires_in", 600))
    while time.time() < deadline:
        time.sleep(interval)
        result = request_json(endpoints["token_endpoint"], "POST", {
            "grant_type": DEVICE_GRANT,
            "client_id": client_id,
            "device_code": started["device_code"],
        })
        error = result.get("error")
        if error in ("authorization_pending", "slow_down"):
            if error == "slow_down":
                interval += 1
            continue
        if error == "access_denied":
            raise RuntimeError("The user denied the device authorization.")
        if error == "expired_token":
            raise RuntimeError("The confirmation code expired. Start again.")
        if result.get("access_token"):
            return save_tokens(path, client_id, result, base)
        raise RuntimeError("Authorization failed: " + str(error or result))
    raise RuntimeError("The confirmation code expired. Start again.")


def rpc(
    base: str,
    credentials_path: Path,
    credentials: dict[str, Any],
    endpoints: dict[str, str],
    method: str,
    params: dict[str, Any] | None = None,
    retry: bool = True,
) -> dict[str, Any]:
    """Call the MCP endpoint; a 401 refreshes or re-authorizes exactly once."""
    payload = {"jsonrpc": "2.0", "id": 1, "method": method, "params": params or {}}
    result = request_json(endpoints["mcp_url"], "POST", payload, {
        "Authorization": "Bearer " + credentials["access_token"],
        "Accept": "application/json, text/event-stream",
    })
    status = result.get("_status")
    if status == 401 and retry:
        renewed = refresh(credentials_path, credentials, endpoints)
        if renewed is None:
            renewed = authorize(base, credentials_path, endpoints)
        # Keep the caller's dict (main holds this reference) in sync with the
        # rotated access/refresh pair so every later RPC uses the new credential.
        credentials.clear()
        credentials.update(renewed)
        return rpc(base, credentials_path, credentials, endpoints, method, params, retry=False)
    if status == 401:
        raise RuntimeError(
            "HTTP 401: the credential was rejected. Run the script again to authorize."
        )
    if status == 403:
        raise RuntimeError(
            "HTTP 403: the signed-in user lacks permission. Do not sign in again "
            "or switch identity; ask for the required role instead."
        )
    if result.get("error"):
        raise RuntimeError("MCP error: " + str(result["error"]))
    return result.get("result", result)


def content_text(result: dict[str, Any]) -> str:
    for part in result.get("content", []):
        if isinstance(part, dict) and part.get("type") == "text":
            return str(part.get("text", ""))
    return json.dumps(result, ensure_ascii=False)


def main() -> None:
    parser = argparse.ArgumentParser(description="CMF MCP device-authorization client")
    parser.add_argument("--base-url", default=os.environ.get("CMF_BASE_URL", ""))
    parser.add_argument(
        "--credentials",
        default=os.environ.get("CMF_CREDENTIALS", "cmf-agent-credentials.json"),
    )
    parser.add_argument("--schema", default="", help="Print one business tool schema and exit")
    parser.add_argument("--call", default="", help="Call a business tool with --arguments JSON")
    parser.add_argument("--arguments", default="{}")
    args = parser.parse_args()

    base = args.base_url.rstrip("/")
    if not base:
        parser.error("Set --base-url or CMF_BASE_URL to the CMF site URL from /agent-connect.")

    endpoints = discover(base)
    credentials_path = Path(args.credentials)
    credentials = load_credentials(credentials_path)
    if credentials is None or credentials.get("base_url") != base:
        credentials = authorize(base, credentials_path, endpoints)
    elif credentials.get("expires_at", 0) < time.time() + 30:
        credentials = refresh(credentials_path, credentials, endpoints) or authorize(
            base, credentials_path, endpoints
        )

    if args.schema:
        result = rpc(base, credentials_path, credentials, endpoints, "tools/call", {
            "name": "cmf_get_tool_schema",
            "arguments": {"tool_name": args.schema},
        })
    elif args.call:
        try:
            arguments = json.loads(args.arguments)
        except json.JSONDecodeError:
            parser.error("--arguments must be a JSON object")
        if not isinstance(arguments, dict):
            parser.error("--arguments must be a JSON object")
        result = rpc(base, credentials_path, credentials, endpoints, "tools/call", {
            "name": "cmf_call_tool",
            "arguments": {"tool_name": args.call, "arguments": arguments},
        })
    else:
        auth = rpc(base, credentials_path, credentials, endpoints, "tools/call", {
            "name": "cmf_authenticate",
            "arguments": {},
        })
        tools = rpc(base, credentials_path, credentials, endpoints, "tools/call", {
            "name": "cmf_list_tools",
            "arguments": {},
        })
        print(content_text(auth))
        print(content_text(tools))
        return

    print(content_text(result))


if __name__ == "__main__":
    try:
        main()
    except (OSError, ValueError, RuntimeError, urllib.error.URLError) as error:
        print("CMF connection error: " + str(error), file=sys.stderr)
        sys.exit(1)
