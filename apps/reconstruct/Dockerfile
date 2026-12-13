# Worker de reconstruction photogrammétrique (COLMAP sur CPU, via les roues pycolmap).
# Aucun accès réseau à l'exécution : le dossier partagé avec l'API est sa seule interface.
FROM python:3.12-slim-bookworm

ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1 \
    OMP_NUM_THREADS=2 OPENBLAS_NUM_THREADS=2 \
    RECONSTRUCT_DIR=/data

# Les roues pycolmap embarquent leurs bibliothèques (OpenMP, BLAS) ; seule la libstdc++ du système est requise.
RUN apt-get update \
 && apt-get install -y --no-install-recommends libstdc++6 \
 && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt
COPY worker.py .

STOPSIGNAL SIGTERM
CMD ["python", "-I", "worker.py"]
