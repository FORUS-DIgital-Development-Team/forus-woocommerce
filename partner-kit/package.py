"""Build the two distributable archives from explicit non-secret payloads."""
from pathlib import Path
from zipfile import ZIP_DEFLATED, ZipFile, ZipInfo
from hashlib import sha256

root = Path(__file__).resolve().parents[1]
dist = root / "dist"
dist.mkdir(exist_ok=True)
for name, directory, files in [
    ("forus-rebate-preview", "forus-rebate-preview", ["forus-rebate-preview.php", "customer-cashback.php", "README.md"]),
    ("forus-partner-rebate-kit", "partner-kit", ["README.md", "openapi.json", "smoke.mjs"]),
]:
    target = dist / (name + ".zip")
    with ZipFile(target, "w") as archive:
        for filename in files:
            entry = ZipInfo(name + "/" + filename, (2026, 1, 1, 0, 0, 0))
            entry.external_attr = 0o100644 << 16
            content = (root / directory / filename).read_bytes().replace(b"\r\n", b"\n")
            archive.writestr(entry, content, compress_type=ZIP_DEFLATED)
    with ZipFile(target) as archive:
        assert archive.testzip() is None and len(archive.namelist()) == len(files)
    print(target.name, sha256(target.read_bytes()).hexdigest())
