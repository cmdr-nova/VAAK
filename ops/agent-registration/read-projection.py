#!/usr/bin/env python3
"""Fixed-command read-only export; never dispatch arbitrary commands."""
import os,sys,time
from pathlib import Path
from notice import COMMAND,validate
def main():
    if os.environ.get("SSH_ORIGINAL_COMMAND") != COMMAND or len(sys.argv)!=2:
        raise SystemExit(1)
    # argv[1] is a constant supplied by the root-managed forced-command wrapper,
    # not forwarded from SSH_ORIGINAL_COMMAND.
    p=Path(sys.argv[1])
    with p.open("rb") as f: raw=f.read(8193)
    validate(raw,int(time.time()))
    sys.stdout.buffer.write(raw)
if __name__=="__main__":
    try:main()
    except Exception:raise SystemExit(1)
