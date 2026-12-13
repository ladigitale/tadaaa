"""Reconstruction photogrammétrique (COLMAP, CPU) des jeux de photos envoyés par les artefacts.

L'API dépose chaque tâche dans un dossier `<RECONSTRUCT_DIR>/jobs/<id>/` :
  job.json     {id, artifact, createdAt, images}   écrit une fois par l'API
  input.zip    photos envoyées (déjà vérifiées par l'API : nombre, tailles, extensions)
Ce worker traite UNE tâche à la fois, la plus ancienne d'abord, et écrit :
  status.json  {state: running|done|failed, step, progress 0..1, stats, error, startedAt, finishedAt}
  out/dataset.zip   images/ + sparse/0/*.bin : jeu COLMAP prêt pour l'entraînement de splats (Brush)
  out/points.ply    nuage de points coloré
Les dossiers plus vieux que RECONSTRUCT_RETENTION_HOURS sont supprimés, comme les envois inachevés.

Aucun accès réseau ni base de données : le dossier partagé est la seule interface avec l'API.
"""

from __future__ import annotations

import json
import multiprocessing as mp
import os
import shutil
import signal
import sys
import time
import traceback
import zipfile
from pathlib import Path, PurePosixPath

ROOT = Path(os.environ.get("RECONSTRUCT_DIR", "/data"))
JOBS = ROOT / "jobs"
THREADS = max(1, int(os.environ.get("RECONSTRUCT_THREADS", "2")))
RETENTION_S = float(os.environ.get("RECONSTRUCT_RETENTION_HOURS", "24")) * 3600
JOB_TIMEOUT_S = int(os.environ.get("RECONSTRUCT_JOB_TIMEOUT", "2400"))
MAX_SIDE = int(os.environ.get("RECONSTRUCT_MAX_SIDE", "1600"))
EXHAUSTIVE_MAX = int(os.environ.get("RECONSTRUCT_EXHAUSTIVE_MAX", "60"))
MIN_IMAGES = 8
MAX_IMAGES = 200
MAX_ENTRY_BYTES = 40 * 1024 * 1024
IMAGE_EXT = {".jpg", ".jpeg", ".png", ".webp"}
POLL_S = 2.0

_stop = False


def now() -> float:
    return time.time()


def iso(ts: float) -> str:
    return time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(ts))


def write_json(path: Path, data: dict) -> None:
    tmp = path.with_name(f".{path.name}.tmp")
    tmp.write_text(json.dumps(data, ensure_ascii=False))
    os.replace(tmp, path)


def read_json(path: Path) -> dict | None:
    try:
        data = json.loads(path.read_text())
        return data if isinstance(data, dict) else None
    except (OSError, ValueError):
        return None


class Status:
    def __init__(self, job: Path):
        self.path = job / "status.json"
        self.data: dict = {"state": "running", "step": "start", "progress": 0.0, "startedAt": iso(now())}
        self.flush()

    def step(self, step: str, progress: float, **extra) -> None:
        self.data.update(step=step, progress=round(progress, 3), **extra)
        self.flush()

    def flush(self) -> None:
        write_json(self.path, self.data)


# --- photos -------------------------------------------------------------------------------------


def ordered_entries(zf: zipfile.ZipFile) -> list[zipfile.ZipInfo]:
    """Photos du ZIP, dans l'ordre de prise si `metadata.jsonl` (export de sonic-capture-set) le donne."""
    photos: dict[str, zipfile.ZipInfo] = {}
    for info in zf.infolist():
        name = PurePosixPath(info.filename)
        if info.is_dir() or any(p.startswith((".", "__MACOSX")) for p in name.parts):
            continue
        if name.suffix.lower() in IMAGE_EXT and 0 < info.file_size <= MAX_ENTRY_BYTES:
            photos[info.filename] = info
    order: list[str] = []
    blurry: set[str] = set()
    meta = next((i for i in zf.infolist() if PurePosixPath(i.filename).name == "metadata.jsonl"), None)
    if meta is not None and meta.file_size < 4 * 1024 * 1024:
        base = PurePosixPath(meta.filename).parent
        for line in zf.read(meta).decode("utf-8", "replace").splitlines():
            try:
                rec = json.loads(line)
            except ValueError:
                continue
            name = rec.get("file_name") or rec.get("file") if isinstance(rec, dict) else None
            if isinstance(name, str):
                full = str(base / name) if str(base) != "." else name
                if full in photos and full not in order:
                    order.append(full)
                    if rec.get("blurry") is True:
                        blurry.add(full)
    rest = sorted(n for n in photos if n not in order)
    names = order + rest
    # Photos floues (repérées à la prise) écartées s'il en reste assez.
    if len(names) - len(blurry) >= MIN_IMAGES:
        names = [n for n in names if n not in blurry]
    return [photos[n] for n in names][:MAX_IMAGES]


def extract_images(src: Path, dest: Path) -> list[str]:
    from PIL import Image, ImageOps

    Image.MAX_IMAGE_PIXELS = 80_000_000
    dest.mkdir(parents=True, exist_ok=True)
    names: list[str] = []
    with zipfile.ZipFile(src) as zf:
        for info in ordered_entries(zf):
            try:
                with zf.open(info) as fh:
                    im = Image.open(fh)
                    im = ImageOps.exif_transpose(im).convert("RGB")
                    im.thumbnail((MAX_SIDE, MAX_SIDE), Image.Resampling.LANCZOS)
                    name = f"{len(names) + 1:04d}.jpg"
                    # Aucune métadonnée recopiée (EXIF, GPS) : seulement les pixels.
                    im.save(dest / name, "JPEG", quality=92)
                    names.append(name)
            except Exception:  # noqa: BLE001 — une photo illisible est ignorée
                continue
    return names


# --- COLMAP ---------------------------------------------------------------------------------------


def reconstruct(job: Path) -> None:
    import pycolmap

    status = Status(job)
    work = job / "work"
    shutil.rmtree(work, ignore_errors=True)
    images = work / "images"
    t0 = now()

    status.step("photos", 0.02)
    names = extract_images(job / "input.zip", images)
    if len(names) < MIN_IMAGES:
        raise ValueError(f"{len(names)} photo(s) lisible(s) : il en faut au moins {MIN_IMAGES}.")

    status.step("points", 0.05, stats={"images": len(names)})
    db = work / "database.db"
    sift = pycolmap.SiftExtractionOptions()
    sift.num_threads = THREADS
    sift.max_num_features = 8192
    pycolmap.extract_features(
        db, images, camera_mode=pycolmap.CameraMode.SINGLE, sift_options=sift, device=pycolmap.Device.cpu
    )
    t1 = now()

    status.step("appariement", 0.4)
    match = pycolmap.SiftMatchingOptions()
    match.num_threads = THREADS
    if len(names) <= EXHAUSTIVE_MAX:
        opts = pycolmap.ExhaustiveMatchingOptions()
        pycolmap.match_exhaustive(db, sift_options=match, matching_options=opts, device=pycolmap.Device.cpu)
    else:
        # Tour d'un objet, photos dans l'ordre de prise : voisins proches + quelques sauts plus loin.
        opts = pycolmap.SequentialMatchingOptions()
        opts.overlap = 15
        opts.quadratic_overlap = True
        opts.num_threads = THREADS
        pycolmap.match_sequential(db, sift_options=match, matching_options=opts, device=pycolmap.Device.cpu)
    t2 = now()

    status.step("reconstruction", 0.65)
    mapper = pycolmap.IncrementalPipelineOptions()
    mapper.num_threads = THREADS
    placed = [0]

    def on_image() -> None:
        placed[0] += 1
        status.step("reconstruction", 0.65 + 0.3 * min(1.0, placed[0] / len(names)), placed=placed[0])

    sparse = work / "sparse"
    models = pycolmap.incremental_mapping(db, images, sparse, options=mapper, next_image_callback=on_image)
    if not models:
        raise ValueError("Aucune reconstruction : pas assez de recouvrement entre les photos.")
    best = max(models.values(), key=lambda r: (r.num_reg_images(), r.num_points3D()))
    t3 = now()

    status.step("export", 0.96)
    out = job / "out"
    shutil.rmtree(out, ignore_errors=True)
    out.mkdir()
    model_dir = work / "model"
    model_dir.mkdir()
    best.write(model_dir)
    kept = write_splat_ply(best, out / ".points.ply")
    os.replace(out / ".points.ply", out / "points.ply")
    registered = sorted({img.name for img in best.images.values()})
    tmp_zip = out / ".dataset.zip"
    with zipfile.ZipFile(tmp_zip, "w") as zf:
        for name in registered:
            zf.write(images / name, f"images/{name}", compress_type=zipfile.ZIP_STORED)
        for f in sorted(model_dir.iterdir()):
            zf.write(f, f"sparse/0/{f.name}", compress_type=zipfile.ZIP_DEFLATED)
    os.replace(tmp_zip, out / "dataset.zip")

    stats = {
        "images": len(names),
        "registered": best.num_reg_images(),
        "points": best.num_points3D(),
        "previewPoints": kept,
        "reprojectionError": round(best.compute_mean_reprojection_error(), 3),
        "trackLength": round(best.compute_mean_track_length(), 2),
        "matching": "exhaustive" if len(names) <= EXHAUSTIVE_MAX else "sequential",
        "seconds": {"points": round(t1 - t0), "matching": round(t2 - t1), "mapping": round(t3 - t2), "total": round(now() - t0)},
        "bytes": {"dataset": (out / "dataset.zip").stat().st_size, "points": (out / "points.ply").stat().st_size},
    }
    shutil.rmtree(work, ignore_errors=True)
    (job / "input.zip").unlink(missing_ok=True)
    status.data.update(state="done", step="done", progress=1.0, stats=stats, placed=stats["registered"], finishedAt=iso(now()))
    status.flush()


SH_C0 = 0.28209479177387814


def write_splat_ply(rec, path: Path) -> int:
    """Nuage de points COLMAP écrit en Gaussian splats (petites sphères colorées) : affichable tel quel
    par les visionneuses de splats (sonic-3d) et point de départ lisible pour l'entraînement.
    Points peu fiables (erreur > 2 px, vus par moins de 3 photos) et points isolés écartés."""
    import numpy as np

    xyz, rgb = [], []
    for p in rec.points3D.values():
        if p.error <= 2.0 and p.track.length() >= 3:
            xyz.append(p.xyz)
            rgb.append(p.color)
    if len(xyz) < 100:  # petit modèle : tout garder
        xyz = [p.xyz for p in rec.points3D.values()]
        rgb = [p.color for p in rec.points3D.values()]
    xyz = np.asarray(xyz, dtype=np.float32).reshape(-1, 3)
    rgb = np.asarray(rgb, dtype=np.float32).reshape(-1, 3)
    if len(xyz) > 50:
        lo, hi = np.percentile(xyz, 1, axis=0), np.percentile(xyz, 99, axis=0)
        pad = (hi - lo) * 0.1
        keep = np.all((xyz >= lo - pad) & (xyz <= hi + pad), axis=1)
        xyz, rgb = xyz[keep], rgb[keep]
        extent = np.maximum(hi - lo, 1e-6)
    else:
        extent = np.maximum(xyz.max(axis=0) - xyz.min(axis=0), 1e-6) if len(xyz) else np.ones(3)
    n = len(xyz)
    # rayon : un peu moins que l'espacement moyen des points dans la boîte qui les contient
    radius = max(float(np.prod(extent) / max(n, 1)) ** (1 / 3) * 0.35, 1e-5)
    data = np.zeros(n, dtype=[(k, "<f4") for k in (
        "x", "y", "z", "nx", "ny", "nz", "f_dc_0", "f_dc_1", "f_dc_2", "opacity",
        "scale_0", "scale_1", "scale_2", "rot_0", "rot_1", "rot_2", "rot_3")])
    data["x"], data["y"], data["z"] = xyz[:, 0], xyz[:, 1], xyz[:, 2]
    for i in range(3):
        data[f"f_dc_{i}"] = (rgb[:, i] / 255.0 - 0.5) / SH_C0
        data[f"scale_{i}"] = np.log(radius)
    data["opacity"] = 3.0  # logit : ~95 % opaque
    data["rot_0"] = 1.0
    header = ["ply", "format binary_little_endian 1.0", f"element vertex {n}"]
    header += [f"property float {name}" for name in data.dtype.names] + ["end_header"]
    with open(path, "wb") as fh:
        fh.write(("\n".join(header) + "\n").encode("ascii"))
        fh.write(data.tobytes())
    return n


def run_child(job: str) -> None:
    os.nice(10)
    try:
        reconstruct(Path(job))
    except Exception as exc:  # noqa: BLE001
        traceback.print_exc()
        fail(Path(job), str(exc) or exc.__class__.__name__)
        sys.exit(1)


def fail(job: Path, message: str) -> None:
    data = read_json(job / "status.json") or {}
    data.update(state="failed", error=message[:500], finishedAt=iso(now()))
    write_json(job / "status.json", data)
    shutil.rmtree(job / "work", ignore_errors=True)
    (job / "input.zip").unlink(missing_ok=True)


# --- file d'attente -------------------------------------------------------------------------------


def created_at(job: Path) -> float:
    meta = read_json(job / "job.json") or {}
    ts = meta.get("createdAtTs")
    return float(ts) if isinstance(ts, (int, float)) else job.stat().st_mtime


def cleanup() -> None:
    if not JOBS.is_dir():
        return
    limit = now() - RETENTION_S
    for job in JOBS.iterdir():
        try:
            if job.name.startswith(".") and job.stat().st_mtime < now() - 2 * 3600:
                shutil.rmtree(job, ignore_errors=True)  # envoi par morceaux abandonné
            elif job.is_dir() and not job.name.startswith(".") and created_at(job) < limit:
                shutil.rmtree(job, ignore_errors=True)
        except OSError:
            continue


def next_job() -> Path | None:
    if not JOBS.is_dir():
        return None
    queued = [
        j
        for j in JOBS.iterdir()
        if j.is_dir() and not j.name.startswith(".") and (j / "job.json").is_file()
        and (j / "input.zip").is_file() and not (j / "status.json").exists()
    ]
    return min(queued, key=created_at) if queued else None


def recover() -> None:
    """Tâche interrompue par un redémarrage : marquée en échec (le visiteur peut renvoyer)."""
    if not JOBS.is_dir():
        return
    for job in JOBS.iterdir():
        st = read_json(job / "status.json") if job.is_dir() else None
        if st and st.get("state") == "running":
            fail(job, "Interrompu par un redémarrage du serveur : renvoyer les photos.")


def main() -> None:
    def stop(*_):
        global _stop
        _stop = True

    signal.signal(signal.SIGTERM, stop)
    signal.signal(signal.SIGINT, stop)
    JOBS.mkdir(parents=True, exist_ok=True)
    recover()
    last_cleanup = 0.0
    print(f"reconstruct: {JOBS}, {THREADS} fil(s), rétention {RETENTION_S / 3600:.0f} h", flush=True)
    while not _stop:
        if now() - last_cleanup > 300:
            cleanup()
            last_cleanup = now()
        job = next_job()
        if job is None:
            time.sleep(POLL_S)
            continue
        print(f"reconstruct: tâche {job.name}", flush=True)
        proc = mp.get_context("spawn").Process(target=run_child, args=(str(job),))
        proc.start()
        deadline = now() + JOB_TIMEOUT_S
        while proc.is_alive() and now() < deadline and not _stop:
            proc.join(1.0)
        if proc.is_alive():
            proc.kill()
            proc.join()
            fail(job, "Arrêté : la reconstruction a dépassé le temps maximal." if not _stop else "Interrompu par un redémarrage du serveur : renvoyer les photos.")
        st = read_json(job / "status.json") or {}
        if st.get("state") == "running":
            fail(job, "La reconstruction s'est arrêtée sans résultat.")
        print(f"reconstruct: tâche {job.name} → {(read_json(job / 'status.json') or {}).get('state')}", flush=True)


if __name__ == "__main__":
    main()
