# A simple script to count lines of code inside source and header files.
#
# Copyright oxiKKK 2023 (c)
#
# Version: 1.1

from __future__ import annotations

import argparse
import os
from dataclasses import dataclass
from datetime import datetime
from pathlib import Path
from typing import TextIO

VERSION = "1.1"

# initialize to current script directory
SCRIPT_DIR = Path(__file__).resolve().parent

# list of extensions to search for
EXTENSIONS = (".php", ".css", ".js", ".html")

# add directory names or project-relative paths here to exclude them
DIR_FILTER = (
    ".git",
    "dumps",
    "app/storage",
)

TAG_ONLY_LINES = frozenset({"<?php", "<?=", "?>"})
BACKTICK = chr(96)


@dataclass(frozen=True)
class FileCount:
    path: Path
    lines: int


def is_filtered_dir(root: Path, directory: Path) -> bool:
    relative = directory.relative_to(root)
    posix = relative.as_posix()
    parts = relative.parts

    for entry in DIR_FILTER:
        normalized = entry.replace("\\", "/").strip("/")
        if not normalized:
            continue

        if "/" in normalized:
            if posix == normalized or posix.startswith(normalized + "/"):
                return True
        elif normalized in parts:
            return True

    return False


def strip_comments(line: str, extension: str, block_state: str | None) -> tuple[str, str | None]:
    """Remove comments from one line while keeping string contents intact.

    Returns the remaining code and the open block-comment state that carries
    over to the next line: None, "c" for /* ... */, or "html" for <!-- ... -->.
    """
    out: list[str] = []
    i = 0
    length = len(line)
    quote = ""

    while i < length:
        if block_state == "html":
            end = line.find("-->", i)
            if end == -1:
                return "".join(out), block_state
            i = end + 3
            block_state = None
            continue

        if block_state == "c":
            end = line.find("*/", i)
            if end == -1:
                return "".join(out), block_state
            i = end + 2
            block_state = None
            continue

        char = line[i]

        if quote:
            out.append(char)
            if char == "\\" and i + 1 < length:
                out.append(line[i + 1])
                i += 2
                continue
            if char == quote:
                quote = ""
            i += 1
            continue

        if char in ('"', "'", BACKTICK):
            quote = char
            out.append(char)
            i += 1
            continue

        if extension in (".php", ".html") and line.startswith("<!--", i):
            block_state = "html"
            i += 4
            continue

        if line.startswith("/*", i):
            block_state = "c"
            i += 2
            continue

        if extension in (".php", ".js") and line.startswith("//", i):
            break

        if extension == ".php" and char == "#":
            break

        out.append(char)
        i += 1

    return "".join(out), block_state


def count_file(path: Path) -> int:
    num_lines = 0
    block_state: str | None = None
    extension = path.suffix.lower()

    with path.open("r", encoding="utf-8", errors="replace") as file_handle:
        for line in file_handle:
            code, block_state = strip_comments(line, extension, block_state)
            stripped = code.strip()

            if not stripped or stripped in TAG_ONLY_LINES:
                continue

            num_lines += 1

    return num_lines


def count_lines(root: Path) -> list[FileCount]:
    files: list[FileCount] = []

    for current_root, dirnames, filenames in os.walk(root):
        current = Path(current_root)
        dirnames[:] = sorted(
            name for name in dirnames if not is_filtered_dir(root, current / name)
        )

        for filename in sorted(filenames):
            path = current / filename

            if path.suffix.lower() not in EXTENSIONS:
                continue

            files.append(FileCount(path=path, lines=count_file(path)))

    files.sort(key=lambda item: (-item.lines, str(item.path).lower()))
    return files


def create_dump_file(dumps_dir: Path) -> tuple[Path, TextIO]:
    dumps_dir.mkdir(parents=True, exist_ok=True)
    now = datetime.now()
    dump_path = dumps_dir / f"lines_{now:%Y-%m-%d_%H%M%S}.txt"
    handle = dump_path.open("w", encoding="utf-8")

    handle.write("//\n")
    handle.write("// File generated automatically by cntlines.py script\n")
    handle.write(f"// Generated at: {now:%Y-%m-%d %H:%M:%S}.\n")
    handle.write(f"// Version: {VERSION}\n")
    handle.write("//\n")

    return dump_path, handle


def parse_args(argv: list[str] | None) -> argparse.Namespace:
    parser = argparse.ArgumentParser(
        description="Count non-empty lines of code in PHP, CSS, JavaScript, and HTML files."
    )
    parser.add_argument("-v", "--verbose", action="store_true", help="print every counted file")
    parser.add_argument(
        "-f",
        "--file",
        action="store_true",
        dest="dump_to_file",
        help="also write the report to a timestamped file in dumps/",
    )
    return parser.parse_args(argv)


def main(argv: list[str] | None = None) -> int:
    args = parse_args(argv)
    root = SCRIPT_DIR
    print(f"applying to '{root}'")

    files = count_lines(root)
    total_lines = sum(item.lines for item in files)

    if args.verbose:
        for index, item in enumerate(files):
            print(f"{index}: {item.path}: {item.lines} lines")

    dump_handle: TextIO | None = None
    dump_path: Path | None = None

    if args.dump_to_file:
        dump_path, dump_handle = create_dump_file(root / "dumps")
        print(f"dumping to {dump_path}")

    def emit(text: str) -> None:
        print(text)
        if dump_handle is not None:
            dump_handle.write(text + "\n")

    try:
        emit("-----------------------------------------")
        emit(f"total lines: {total_lines} in {len(files)} files.")
        emit("")
        emit("Top 10 files by line count:")

        for index, item in enumerate(files[:10]):
            emit(f"{index}: {item.path}: {item.lines} lines")

        print("")
    finally:
        if dump_handle is not None:
            dump_handle.close()

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
