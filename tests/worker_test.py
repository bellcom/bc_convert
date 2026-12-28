"""Local worker protocol and input-validation tests. No native PDF tools needed."""

import importlib.util
import io
import json
from pathlib import Path
import tempfile
import unittest
import zipfile

spec = importlib.util.spec_from_file_location('worker', Path(__file__).resolve().parents[1] / 'worker/bc-convert-worker.py')
worker = importlib.util.module_from_spec(spec)
spec.loader.exec_module(worker)


def packet(data=b'hello', **changes):
    header = {'version': 1, 'format': 'txt', 'metadata': 'strip', 'length': len(data)}
    header.update(changes)
    return json.dumps(header).encode() + b'\n' + data


def exchange(raw, converter=None):
    result = io.BytesIO()
    def fake(work, path, kind, policy):
        worker.validate(path, kind)
        output = work / 'clean.pdf'
        output.write_bytes(b'%PDF-1.7\nSynthetic protocol response\n')
        return output
    worker.serve(io.BytesIO(raw), result, converter or fake)
    header, body = result.getvalue().split(b'\n', 1)
    return json.loads(header), body


class ProtocolTest(unittest.TestCase):
    def test_valid(self):
        header, data = exchange(packet())
        self.assertTrue(header['ok'])
        self.assertEqual(header['length'], len(data))
        self.assertTrue(data.startswith(b'%PDF-'))

    def test_invalid_requests(self):
        cases = [(packet(version=True), 'invalid_request'), (packet(length=0), 'invalid_size'),
                 (packet(length=worker.MAX_INPUT + 1), 'invalid_size'),
                 (packet(format='../docx'), 'unsupported_format'), (packet(metadata='anything'), 'invalid_request'),
                 (packet(length=10), 'incomplete_upload'), (packet(data=b'\xff'), 'invalid_document'),
                 (b'{' + b'x' * 1025 + b'\n', 'invalid_request'), (b'invalid\n', 'invalid_request')]
        for raw, expected in cases:
            with self.subTest(expected=expected):
                result, body = exchange(raw)
                self.assertEqual(result, {'ok':False,'error':expected})
                self.assertEqual(body, b'')

    def test_no_error_details(self):
        def fail(*args):
            raise RuntimeError('private filename or contents')
        self.assertEqual(exchange(packet(), fail), ({'ok':False,'error':'worker_error'}, b''))

    def test_wrong_output(self):
        def fake(work, *args):
            output = work / 'bad.pdf'; output.write_bytes(b'not a PDF'); return output
        self.assertEqual(exchange(packet(), fake)[0]['error'], 'invalid_output')

    def test_zip_validation(self):
        def document(extra=None):
            stream = io.BytesIO()
            with zipfile.ZipFile(stream, 'w') as archive:
                archive.writestr('[Content_Types].xml', '<Types/>')
                archive.writestr('word/document.xml', '<document/>')
                if extra:
                    archive.writestr(extra, 'dummy')
            return stream.getvalue()
        self.assertTrue(exchange(packet(document(), format='docx'))[0]['ok'])
        self.assertEqual(exchange(packet(document('../escape'), format='docx'))[0]['error'], 'invalid_document')
        self.assertEqual(exchange(packet(document('word/vbaProject.bin'), format='docx'))[0]['error'], 'unsupported_format')
        self.assertEqual(exchange(packet(document(), format='xlsx'))[0]['error'], 'invalid_document')

    def test_policy_pipeline(self):
        with tempfile.TemporaryDirectory() as temp:
            work = Path(temp); path = work / 'input.txt'; path.write_text('test')
            previous = worker.run_tool
            calls = []
            def mock(args, cwd, env, timeout):
                calls.append(args)
                if args[0] == worker.LO:
                    (work / 'input.pdf').write_bytes(b'%PDF-1.7\nmock')
                elif '--remove-info' in args:
                    Path(args[-1]).write_bytes(b'%PDF-1.7\nclean')
            worker.run_tool = mock
            try:
                self.assertEqual(worker.convert(work, path, 'txt', 'strip').name, 'clean.pdf')
                self.assertTrue(any('--remove-info' in call and '--remove-metadata' in call for call in calls))
                calls.clear()
                self.assertEqual(worker.convert(work, path, 'txt', 'preserve').name, 'input.pdf')
                self.assertFalse(any('--remove-info' in call for call in calls))
                self.assertIn('--check', calls[-1])
            finally:
                worker.run_tool = previous


if __name__ == '__main__':
    unittest.main(verbosity=2)
