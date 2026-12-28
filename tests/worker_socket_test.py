"""Run as bcconvert on the target server, with an approved test input."""
import argparse
import json
import os
from pathlib import Path
import socket

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('input', type=Path)
parser.add_argument('output', type=Path)
parser.add_argument('--metadata', choices=['strip', 'preserve'], default='strip')
args = parser.parse_args()
os.umask(0o077)
length = args.input.stat().st_size
if not 1 <= length <= 10 * 1024 * 1024:
    raise SystemExit('Invalid input size')
if args.output.exists() or args.output.is_symlink():
    raise SystemExit('Output already exists')
with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as conn:
    conn.settimeout(110)
    conn.connect('/run/bc-convert/worker.sock')
    conn.sendall(json.dumps({'version':1, 'format':args.input.suffix[1:].lower(), 'metadata':args.metadata, 'length':length}).encode() + b'\n')
    with args.input.open('rb') as source:
        while data := source.read(65536):
            conn.sendall(data)
    with conn.makefile('rb') as response:
        header = json.loads(response.readline(1025))
        if header.get('ok') is not True:
            raise SystemExit('Worker rejected test: ' + str(header.get('error', 'unknown')))
        size = header['length']
        if type(size) is not int or not 1 <= size <= 25 * 1024 * 1024:
            raise SystemExit('Invalid response size')
        pdf = response.read(size)
        if len(pdf) != size or not pdf.startswith(b'%PDF-'):
            raise SystemExit('Invalid response')
        with args.output.open('xb') as target:
            target.write(pdf)
        args.output.chmod(0o600)
        print('OK:', size, 'bytes;', header.get('duration_ms'), 'ms; policy:', args.metadata)
