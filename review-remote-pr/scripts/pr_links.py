#!/usr/bin/env python3
"""Build web links to a line range of a PR (GitHub) or MR (GitLab).

Prints up to two lines:
  diff: <link into the PR/MR diff, where a review comment can be added>
  blob: <link to the file at the head SHA, highlighted lines>

GitHub diff anchors: #diff-<sha256(path)>R<line>[-R<line>], which point at the line itself.
GitLab diff anchors: #<sha1(path)>, which point at the file in the MR diff. A GitLab
line anchor also needs the old-side line number, which this script does not know.
"""
import argparse
import hashlib
import re
import sys
from urllib.parse import quote


def main() -> int:
    p = argparse.ArgumentParser()
    p.add_argument("--host", choices=["github", "gitlab"], required=True)
    p.add_argument("--web-url", required=True, help="PR/MR web URL, e.g. https://github.com/o/r/pull/12")
    p.add_argument("--sha", required=True, help="head commit SHA")
    p.add_argument("--path", required=True, help="repo-relative file path")
    p.add_argument("--start", type=int, required=True)
    p.add_argument("--end", type=int)
    p.add_argument("--in-diff", action="store_true", help="the lines are inside a diff hunk")
    a = p.parse_args()

    path = a.path.replace("\\", "/").lstrip("/")
    end = a.end if a.end and a.end > a.start else None
    url = a.web_url.rstrip("/")
    url = re.sub(r"/(files|diffs|commits|changes)$", "", url)
    enc_path = quote(path)

    if a.host == "github":
        m = re.match(r"^(.*)/pull/\d+$", url)
        if not m:
            print("error: --web-url does not look like a GitHub PR URL", file=sys.stderr)
            return 2
        repo = m.group(1)
        if a.in_diff:
            h = hashlib.sha256(path.encode()).hexdigest()
            rng = f"R{a.start}" + (f"-R{end}" if end else "")
            print(f"diff: {url}/files#diff-{h}{rng}")
        rng = f"L{a.start}" + (f"-L{end}" if end else "")
        print(f"blob: {repo}/blob/{a.sha}/{enc_path}#{rng}")
    else:
        m = re.match(r"^(.*)/-/merge_requests/\d+$", url)
        if not m:
            print("error: --web-url does not look like a GitLab MR URL", file=sys.stderr)
            return 2
        repo = m.group(1)
        if a.in_diff:
            h = hashlib.sha1(path.encode()).hexdigest()
            print(f"diff: {url}/diffs#{h}  (file in MR diff; go to line {a.start})")
        rng = f"L{a.start}" + (f"-{end}" if end else "")
        print(f"blob: {repo}/-/blob/{a.sha}/{enc_path}#{rng}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
