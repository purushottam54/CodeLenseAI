"""
CodeLens AI Engine — Common I/O Utilities
"""
import sys
import json
import os

if hasattr(sys.stdout, "reconfigure"):
    sys.stdout.reconfigure(encoding="utf-8", errors="replace")
if hasattr(sys.stderr, "reconfigure"):
    sys.stderr.reconfigure(encoding="utf-8", errors="replace")


def read_job(job_path: str) -> dict:
    """
    Read and validate a job JSON file.
    """
    if not job_path or not os.path.exists(job_path):
        print_error(f"Job file not found: {job_path}")

    try:
        with open(job_path, "r", encoding="utf-8") as f:
            job_data = json.load(f)
    except Exception as e:
        print_error(f"Failed to parse job JSON: {str(e)}")

    if not isinstance(job_data, dict):
        print_error("Invalid job payload: must be a JSON object")

    source_path = job_data.get("source_path")
    if not source_path or not os.path.exists(source_path):
        print_error(f"Project source directory not found: {source_path}")

    return job_data


def print_result(data: dict) -> None:
    """
    Output the final JSON response to stdout.
    All debug messages must go to stderr.
    """
    output = json.dumps(data, ensure_ascii=True)
    sys.stdout.write(output + "\n")
    sys.stdout.flush()
    sys.exit(0)


def print_error(message: str, details: str = None) -> None:
    """
    Log error details to stderr and output JSON error to stdout with exit code 1.
    """
    if details:
        sys.stderr.write(f"[ENGINE ERROR] {message}\nDetails: {details}\n")
    else:
        sys.stderr.write(f"[ENGINE ERROR] {message}\n")
    sys.stderr.flush()

    err_payload = {
        "ok": False,
        "error": message,
    }
    sys.stdout.write(json.dumps(err_payload, ensure_ascii=False) + "\n")
    sys.stdout.flush()
    sys.exit(1)
