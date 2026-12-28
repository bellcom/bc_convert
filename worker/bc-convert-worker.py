#!/usr/bin/python3
"""One BC Convert request on stdin/stdout; launched by systemd per connection."""

import json
import os
import pathlib
import shutil
import stat
import subprocess
import sys
import tempfile
import time
import zipfile

MAX_INPUT = 10 * 1024 * 1024
MAX_OUTPUT = 25 * 1024 * 1024
MAX_EXPANDED = 100 * 1024 * 1024
MAX_ENTRIES = 2048
MAX_HEADER = 1024
FORMATS = {
    'docx': ('word/document.xml', 'writer_pdf_Export'),
    'xlsx': ('xl/workbook.xml', 'calc_pdf_Export'),
    'pptx': ('ppt/presentation.xml', 'impress_pdf_Export'),
    'odt': ('application/vnd.oasis.opendocument.text', 'writer_pdf_Export'),
    'ods': ('application/vnd.oasis.opendocument.spreadsheet', 'calc_pdf_Export'),
    'odp': ('application/vnd.oasis.opendocument.presentation', 'impress_pdf_Export'),
    'txt': (None, 'writer_pdf_Export'),
}
POLICIES = ('strip', 'preserve')
LO = '/usr/bin/libreoffice'
QPDF = '/usr/bin/qpdf'


class ConversionError(Exception):
    def __init__(self, code):
        super().__init__(code)
        self.code = code


def read_header(stream):
    line = stream.readline(MAX_HEADER + 1)
    if len(line) > MAX_HEADER or not line.endswith(b'\n'):
        raise ConversionError('invalid_request')
    try:
        header = json.loads(line.decode('utf-8'))
    except (ValueError, UnicodeError) as exc:
        raise ConversionError('invalid_request') from exc
    if not isinstance(header, dict) or set(header) != {'version', 'format', 'metadata', 'length'}:
        raise ConversionError('invalid_request')
    if type(header['version']) is not int or header['version'] != 1:
        raise ConversionError('invalid_request')
    if type(header['length']) is not int or not 1 <= header['length'] <= MAX_INPUT:
        raise ConversionError('invalid_size')
    if not isinstance(header['format'], str) or header['format'] not in FORMATS:
        raise ConversionError('unsupported_format')
    if not isinstance(header['metadata'], str) or header['metadata'] not in POLICIES:
        raise ConversionError('invalid_request')
    return header


def receive(stream, path, length):
    with path.open('xb') as target:
        while length:
            data = stream.read(min(length, 65536))
            if not data:
                raise ConversionError('incomplete_upload')
            target.write(data)
            length -= len(data)


def validate(path, kind):
    if kind == 'txt':
        try:
            # Bound by MAX_INPUT and reject NUL/binary data.
            if '\x00' in path.read_text(encoding='utf-8-sig'):
                raise ConversionError('invalid_document')
        except UnicodeError as exc:
            raise ConversionError('invalid_document') from exc
        return
    try:
        with zipfile.ZipFile(path) as archive:
            entries = archive.infolist()
            if not 1 <= len(entries) <= MAX_ENTRIES:
                raise ConversionError('invalid_document')
            uncompressed = 0
            names = set()
            for entry in entries:
                name = entry.filename
                normalized = pathlib.PurePosixPath(name)
                if (not name or name in names or normalized.is_absolute()
                        or '..' in normalized.parts or '\\' in name
                        or entry.flag_bits & 1 or stat.S_ISLNK(entry.external_attr >> 16)):
                    raise ConversionError('invalid_document')
                if 'vbaproject.bin' in name.lower():
                    raise ConversionError('unsupported_format')
                names.add(name)
                uncompressed += entry.file_size
                if uncompressed > MAX_EXPANDED:
                    raise ConversionError('invalid_size')
            expected = FORMATS[kind][0]
            if kind in ('docx', 'xlsx', 'pptx'):
                if '[Content_Types].xml' not in names or expected not in names:
                    raise ConversionError('invalid_document')
            else:
                if 'mimetype' not in names or 'content.xml' not in names:
                    raise ConversionError('invalid_document')
                if archive.getinfo('mimetype').file_size > 256 or archive.read('mimetype') != expected.encode('ascii'):
                    raise ConversionError('invalid_document')
    except (zipfile.BadZipFile, OSError, RuntimeError, NotImplementedError) as exc:
        raise ConversionError('invalid_document') from exc


def run_tool(args, work, env, timeout):
    try:
        subprocess.run(args, cwd=work, env=env, stdin=subprocess.DEVNULL,
                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                       timeout=timeout, check=True)
    except subprocess.TimeoutExpired as exc:
        raise ConversionError('conversion_timeout') from exc
    except (OSError, subprocess.CalledProcessError) as exc:
        raise ConversionError('conversion_failed') from exc


def validate_pdf(path):
    if not path.is_file() or path.is_symlink() or not 1 <= path.stat().st_size <= MAX_OUTPUT:
        raise ConversionError('invalid_output')
    with path.open('rb') as result:
        if result.read(5) != b'%PDF-':
            raise ConversionError('invalid_output')


def convert(work, input_path, kind, metadata):
    validate(input_path, kind)
    env = {'PATH': '/usr/bin:/bin', 'HOME': str(work), 'TMPDIR': str(work),
           'XDG_CACHE_HOME': str(work / 'cache'), 'XDG_CONFIG_HOME': str(work / 'config'),
           'LANG': 'C.UTF-8'}
    run_tool([LO, '-env:UserInstallation=' + (work / 'profile').as_uri(),
              '--headless', '--norestore', '--nodefault', '--nofirststartwizard',
              '--convert-to', 'pdf:' + FORMATS[kind][1], '--outdir', str(work), str(input_path)], work, env, 60)
    original = work / 'input.pdf'
    validate_pdf(original)
    if metadata == 'strip':
        output = work / 'clean.pdf'
        run_tool([QPDF, '--remove-info', '--remove-metadata', str(original), str(output)], work, env, 15)
    else:
        output = original
    validate_pdf(output)
    run_tool([QPDF, '--check', str(output)], work, env, 15)
    return output


def write_header(stream, data):
    stream.write(json.dumps(data, separators=(',', ':')).encode('ascii') + b'\n')
    stream.flush()


def serve(source, destination, converter=convert):
    started = time.monotonic()
    response_started = False
    # Prepare the complete PDF before responding. Never return error text as PDF.
    try:
        with tempfile.TemporaryDirectory(prefix='bc-convert-') as name:
            work = pathlib.Path(name)
            header = read_header(source)
            input_path = work / ('input.' + header['format'])
            receive(source, input_path, header['length'])
            output = converter(work, input_path, header['format'], header['metadata'])
            validate_pdf(output)
            with output.open('rb') as document:
                length = output.stat().st_size
                response_started = True
                write_header(destination, {'ok': True, 'length': length,
                             'duration_ms': int((time.monotonic() - started) * 1000)})
                # If the peer disconnects mid-response, close; do not emit another header.
                try:
                    shutil.copyfileobj(document, destination, 65536)
                    destination.flush()
                except OSError:
                    return
                return
    except ConversionError as exc:
        error = exc.code
    except Exception:
        # Do not log paths, document contents, or utility stderr.
        error = 'worker_error'
    if response_started:
        return
    try:
        write_header(destination, {'ok': False, 'error': error})
    except OSError:
        pass


if __name__ == '__main__':
    os.umask(0o077)
    serve(sys.stdin.buffer, sys.stdout.buffer)
