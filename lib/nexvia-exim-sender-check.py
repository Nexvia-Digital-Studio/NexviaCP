#!/usr/bin/env python3
"""usage: nexvia-exim-sender-check.py EXIM_CONFIG

Add the "send only as your own domains" rules to an Exim configuration made
from the Hestia template. Without them any mailbox on the server could send,
DKIM signed, in the name of every other customer. Idempotent. Exit code: 0
changed, 3 already there, 1 not a known configuration.
"""
import os
import sys

MACRO = """
# Home of the account that owns the authenticated mailbox, and whether a domain
# that is hosted here belongs to it.
AUTH_HOME = ${extract{5}{:}{${lookup{${lc:${local_part:$authenticated_id}}}lsearch{/etc/exim4/domains/${lookup{${lc:${domain:$authenticated_id}}}dsearch{/etc/exim4/domains/}}/passwd}}}}
"""
RCPT = """# Customers send only as domains of their own account (envelope sender)
  deny    authenticated = *
          sender_domains = +local_domains
          !condition    = ${lookup{${lc:$sender_address_domain}}dsearch{/etc/exim4/domains/}{${if exists{AUTH_HOME/conf/mail/$value/accounts}{yes}{no}}}{no}}
          message       = $sender_address_domain belongs to another account on this server

"""
DATA = """# The same for the visible From: address, which also selects the DKIM key
  deny    authenticated = *
          condition     = ${if eq{${domain:$h_from:}}{}{no}{${lookup{${lc:${domain:$h_from:}}}dsearch{/etc/exim4/domains/}{yes}{no}}}}
          !condition    = ${lookup{${lc:${domain:$h_from:}}}dsearch{/etc/exim4/domains/}{${if exists{AUTH_HOME/conf/mail/$value/accounts}{yes}{no}}}{no}}
          message       = ${lc:${domain:$h_from:}} belongs to another account on this server

"""
PLACES = (("\nacl_smtp_connect", MACRO, 0),
          ("# Limit per email account for SMTP auhenticated users\n", RCPT, 0),
          ("\nacl_check_data:\n", DATA, 1))


def main(path):
    with open(path, encoding="utf-8") as fh:
        text = fh.read()
    if "AUTH_HOME" in text:
        return 3
    for mark, block, after in PLACES:
        if text.count(mark) != 1:
            print(f"unknown configuration: {mark.strip()!r}", file=sys.stderr)
            return 1
        text = text.replace(mark, mark + block if after else block + mark.lstrip("\n") if mark[0] != "\n"
                            else "\n" + block.strip("\n") + "\n" + mark[1:])
    info = os.stat(path)
    with open(path + ".new", "w", encoding="utf-8") as fh:
        fh.write(text)
    os.chmod(path + ".new", info.st_mode & 0o7777)
    if os.geteuid() == 0:
        os.chown(path + ".new", info.st_uid, info.st_gid)
    os.replace(path + ".new", path)
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1]))
