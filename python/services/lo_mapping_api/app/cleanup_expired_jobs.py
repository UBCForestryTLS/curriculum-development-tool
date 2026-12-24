"""Remove expired job records with python -m app.cleanup_expired_jobs."""

import argparse
import sys

from botocore.exceptions import BotoCoreError, ClientError
from pydantic import ValidationError

from app.job_store import MappingJobStore


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(
        description="Delete expired mapping jobs and their pairs from the configured DynamoDB table.",
        epilog="Uses your AWS login. Run from lo_mapping_api with AWS_REGION and LO_MAPPING_DYNAMODB_TABLE configured.",
    )
    parser.add_argument("--max-jobs", type=int, default=10, help="Maximum expired jobs visited (1-100, default 10).")
    parser.add_argument("--pair-limit", type=int, default=100, help="Maximum pairs deleted per job (1-100, default 100).")
    args = parser.parse_args(argv)
    if not 1 <= args.max_jobs <= 100 or not 1 <= args.pair_limit <= 100:
        parser.error("Both limits must be between 1 and 100.")

    try:
        # Cleanup is an administrative operation, not a public API route or part of running a batch.
        totals = MappingJobStore().cleanup_expired_jobs(max_jobs=args.max_jobs, pair_limit=args.pair_limit)
    except ValidationError:
        print("Invalid configuration. Set AWS_REGION and LO_MAPPING_DYNAMODB_TABLE.", file=sys.stderr)
        return 1
    except (BotoCoreError, ClientError):
        # Earlier deletes remain saved. Running again continues with whatever is left.
        print("Cleanup stopped. Check AWS access and the connection, then rerun to continue.", file=sys.stderr)
        return 1

    print(f"Deleted jobs: {totals['deleted_jobs']} | Deleted pairs: {totals['deleted_pairs']}")
    print(f"Jobs with pairs left: {totals['unfinished_jobs']}. Rerun to continue cleanup or check for more expired jobs.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
