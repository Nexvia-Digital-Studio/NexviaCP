#!/usr/bin/env python3
"""usage: nexvia-shift-owner.py DIR OFFSET

Add OFFSET to the owner and group ids below DIR. Used when a Docker volume is
restored on a server whose daemon maps container users to another id range."""
import os
import stat
import sys


def move(path, shift):
    info = os.lstat(path)
    os.lchown(path, max(0, info.st_uid + shift), max(0, info.st_gid + shift))
    if not stat.S_ISLNK(info.st_mode):  # chown clears setuid/setgid
        os.chmod(path, stat.S_IMODE(info.st_mode))


root, offset = sys.argv[1], int(sys.argv[2])
move(root, offset)
for folder, dirs, files in os.walk(root):
    for name in dirs + files:
        move(os.path.join(folder, name), offset)
