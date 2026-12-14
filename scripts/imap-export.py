#!/usr/bin/env python3
"""Read a mailbox on a trusted device and export local EML files for browser import."""

import argparse
import getpass
import imaplib
import os
from pathlib import Path
import ssl
import sys
import warnings


def checked(reply):
    status, data = reply
    if status != "OK":
        raise RuntimeError("IMAP operation failed")
    return data


def export_messages(client, folder, directory):
    # Quote folder names with spaces. Never change message flags on the origin.
    quoted = '"' + folder.replace('\\', '\\\\').replace('"', '\\"') + '"'
    checked(client.select(quoted, readonly=True))
    ids = checked(client.uid("SEARCH", None, "ALL"))[0].split()
    if any(not uid.isdigit() for uid in ids):
        raise RuntimeError("Invalid UID")
    directory.mkdir(mode=0o700, exist_ok=False)
    for uid in ids:
        response = checked(client.uid("FETCH", uid, "(BODY.PEEK[])"))
        bodies = [part[1] for part in response if isinstance(part, tuple)]
        if len(bodies) != 1 or not bodies[0]:
            raise RuntimeError("Missing or incomplete message")
        output = directory / (uid.decode("ascii") + ".eml")
        partial = output.with_suffix(".partial")
        with os.fdopen(os.open(partial, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600), "wb") as stream:
            stream.write(bodies[0])
            stream.flush()
            os.fsync(stream.fileno())
        partial.rename(output)
    return len(ids)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("host", help="IMAP hostname, TLS on port 993")
    parser.add_argument("username")
    parser.add_argument("directory", type=Path, help="New, private directory for plaintext mail")
    parser.add_argument("--folder", default="INBOX", help="IMAP folder name in server encoding")
    args = parser.parse_args()
    if any(ord(c) < 32 or ord(c) == 127 for c in args.folder + args.username):
        parser.error("Control characters are not allowed")
    if args.directory.exists():
        parser.error("Choose a new directory")
    warnings.simplefilter("error", getpass.GetPassWarning)
    try:
        with imaplib.IMAP4_SSL(args.host, ssl_context=ssl.create_default_context(), timeout=60) as client:
            checked(client.login(args.username, getpass.getpass("IMAP password: ")))
            count = export_messages(client, args.folder, args.directory)
    except (OSError, EOFError, ValueError, RuntimeError, imaplib.IMAP4.error, getpass.GetPassWarning):
        sys.exit("Export stopped. Check TLS, login, folder and disk. Keep completed files. Retry in a new directory.")
    print(f"Exported {count} local plaintext files. Import the .eml files in Mail and verify before removing local copies.")


if __name__ == "__main__":
    main()
