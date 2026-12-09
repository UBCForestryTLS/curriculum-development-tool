import base64
import hashlib
import json
import re
from datetime import UTC, datetime
from time import time
from uuid import UUID, uuid4

import boto3
from boto3.dynamodb.conditions import Attr, ConditionExpressionBuilder, Key
from botocore.config import Config

from app.config import get_settings
from app.job_models import MappingJobRequest, MappingJobRetryInputs


# Batches aim to finish within 20 seconds. Leave extra time for active calls and cleanup.
# An interrupted batch can be replaced after this expires, without deleting the job.
BATCH_LOCK_SECONDS = 60


class MappingJobConflictError(ValueError):
    """The job ID is already being used for different mapping inputs."""


class MappingJobRetryError(ValueError):
    """The source job is not ready for a failed-pair retry, or the new ID is invalid."""


class MappingJobExpiredError(ValueError):
    """The job's retention period has ended, even if cleanup has not removed it yet."""


class InvalidResultsCursorError(ValueError):
    """The results cursor is malformed or belongs to a different job."""


class MappingJobLockError(ValueError):
    """Another batch holds the job lock, or this batch no longer owns it."""


class MappingJobStore:
    """Store job summaries and individual CLO-PLO pairs in the same DynamoDB table."""

    def __init__(self, table=None, *, config: Config | None = None):
        """Use the configured DynamoDB table, or a supplied table for tests."""
        if table is None:
            settings = get_settings()
            # The SDK defaults can wait longer than the gateway's 30 second limit.
            # Keep these calls short and let Laravel handle retries instead of adding more waiting here.
            # This limits each DynamoDB call, not the whole API request.
            config = Config(
                connect_timeout=2,
                read_timeout=3,
                retries={"mode": "standard", "total_max_attempts": 1},
            ).merge(config or Config())
            # This points to an existing table; it does not create one.
            table = boto3.resource("dynamodb", region_name=settings.aws_region, config=config).Table(
                settings.dynamodb_table_name
            )
        self.table = table

    @staticmethod
    def _key(job_id: UUID | str) -> dict[str, str]:
        """Build the summary key. Pair records share this pk but use their own sk values."""
        return {"pk": f"JOB#{UUID(str(job_id))}", "sk": "METADATA"}

    def create(self, request: MappingJobRequest) -> dict[str, object]:
        """Create the job and all pairs, or resume creation for the same job and inputs."""
        pairs = [
            {
                "clo_id": clo.l_outcome_id,
                "plo_id": plo.pl_outcome_id,
                "clo_text": clo.l_outcome,
                "plo_text": plo.pl_outcome,
            }
            for clo in request.course_learning_outcomes
            for plo in request.program_learning_outcomes
        ]
        return self._create_job(request.model_dump(mode="json"), pairs)

    def create_retry(
        self, source_job_id: UUID | str, job_id: UUID | str, *, fallback_inputs: MappingJobRetryInputs | None = None,
    ) -> dict[str, object] | None:
        """Retry the source's failed pairs, using Laravel's saved inputs only if that source is gone."""
        source_job_id, job_id = str(UUID(str(source_job_id))), str(UUID(str(job_id)))
        if source_job_id == job_id:
            raise MappingJobRetryError("Retry job must use a new job ID.")
        if fallback_inputs is not None and str(fallback_inputs.job_id) != job_id:
            raise MappingJobRetryError("Fallback inputs must use the new retry job ID.")

        try:
            source = self.get(source_job_id)
        except MappingJobExpiredError:
            if fallback_inputs is None:
                raise
            source = None
        if source is None:
            if fallback_inputs is None:
                return None
            # Laravel keeps the imported failures and original inputs after AWS retention ends.
            # Only a missing or expired source uses this fallback; storage failures still propagate.
            return self._create_retry_from_saved_inputs(source_job_id, fallback_inputs)
        if not source["pairs_ready"] or source["status"] not in ("completed", "failed"):
            raise MappingJobRetryError("Only finished jobs can be retried.")

        # Keep the original outcomes intact by copying only the failed pairs into a new job.
        # Sending their CLO and PLO lists through normal job creation would rebuild every
        # combination, which could include pairs that already succeeded.
        pairs = [
            {
                "clo_id": int(pair["clo_id"]),
                "plo_id": int(pair["plo_id"]),
                "clo_text": pair["clo_text"],
                "plo_text": pair["plo_text"],
            }
            for pair in self.get_pairs(source_job_id)
            if not pair["processed"] and pair["error"] is not None
        ]
        if not pairs:
            raise MappingJobRetryError("Job has no failed pairs to retry.")

        # Include the source and exact inputs in the fingerprint so reusing an ID cannot change the work.
        inputs = {
            "job_id": job_id,
            "retry_of_job_id": source_job_id,
            "course_id": int(source["course_id"]),
            "program_id": int(source["program_id"]),
            "mapping_scales": [
                {**scale, "map_scale_id": int(scale["map_scale_id"])}
                for scale in source["mapping_scale_options"]
            ],
            "pairs": pairs,
        }
        return self._create_job(inputs, pairs)

    def _create_retry_from_saved_inputs(self, source_job_id: str, request: MappingJobRetryInputs) -> dict[str, object]:
        """Rebuild only Laravel's saved failed pairs, preserving the original outcomes and levels."""
        clos = {clo.l_outcome_id: clo.l_outcome for clo in request.course_learning_outcomes}
        plos = {plo.pl_outcome_id: plo.pl_outcome for plo in request.program_learning_outcomes}
        pairs = [
            {"clo_id": pair.clo_id, "plo_id": pair.plo_id, "clo_text": clos[pair.clo_id], "plo_text": plos[pair.plo_id]}
            for pair in request.pairs
        ]
        # Match DynamoDB's pair order so a lost retry response can be recovered even if
        # the source expires between attempts. Both paths must fingerprint the same inputs.
        pairs.sort(key=lambda pair: f"LO_PAIR#{pair['clo_id']}-{pair['plo_id']}")
        inputs = request.model_dump(mode="json", exclude={"course_learning_outcomes", "program_learning_outcomes"})
        inputs.update(retry_of_job_id=source_job_id, pairs=pairs)
        return self._create_job(inputs, pairs)

    def _create_job(self, inputs: dict[str, object], pairs: list[dict[str, object]]) -> dict[str, object]:
        """Share conditional creation and recovery between normal jobs and failed-pair retries."""
        job_id = inputs["job_id"]
        # Fingerprint the inputs so retries can reuse a job only when the work is unchanged.
        input_json = json.dumps(inputs, sort_keys=True, ensure_ascii=False)
        input_hash = hashlib.sha256(input_json.encode("utf-8")).hexdigest()
        record = {
            **self._key(job_id),
            # Index keys for looking up jobs by course or program.
            "GSI1PK": f"COURSE#{inputs['course_id']}",
            "GSI1SK": f"JOB#{job_id}",
            "GSI2PK": f"PROGRAM#{inputs['program_id']}",
            "GSI2SK": f"JOB#{job_id}",
            "job_id": job_id,
            "course_id": inputs["course_id"],
            "program_id": inputs["program_id"],
            "total_clos": len({pair["clo_id"] for pair in pairs}),
            "total_plos": len({pair["plo_id"] for pair in pairs}),
            # Retry jobs contain specific pairs, so their total is not CLO count times PLO count.
            "total_pairs": len(pairs),
            # Successfully processed pairs can be unmapped, so keep this count separate.
            "processed_pairs": 0,
            "mapped_pairs": 0,
            "errored_pairs": 0,
            "status": "pending",
            "created_at": datetime.now(UTC).isoformat(),
            # Save the allowed levels once so later processing uses the original definitions.
            "mapping_scale_options": inputs["mapping_scales"],
            "input_hash": input_hash,
            "pairs_ready": False,
        }
        if "retry_of_job_id" in inputs:
            record["retry_of_job_id"] = inputs["retry_of_job_id"]

        try:
            self.table.put_item(Item=record, ConditionExpression=Attr("pk").not_exists())
        except self.table.meta.client.exceptions.ConditionalCheckFailedException:
            record = self.get(job_id)
            if record is None:
                raise
            if record["input_hash"] != input_hash:
                raise MappingJobConflictError("Job ID already exists with different inputs.") from None

        if record["pairs_ready"]:
            return record

        self._create_pairs(job_id, pairs)

        # Only make the job ready after every pair is saved. Processing must check this flag.
        # If creation stops early, retrying adds missing pairs without resetting existing ones.
        response = self.table.update_item(
            Key=self._key(job_id),
            UpdateExpression="SET pairs_ready = :ready",
            ExpressionAttributeValues={":ready": True},
            ConditionExpression=Attr("input_hash").eq(input_hash),
            ReturnValues="ALL_NEW",
        )
        return response["Attributes"]

    def _create_pairs(self, job_id: str, pairs: list[dict[str, object]]) -> None:
        """Save the supplied pairs with empty outcomes, without replacing records already stored."""
        for pair in pairs:
            record = {
                "pk": f"JOB#{job_id}",
                "sk": f"LO_PAIR#{pair['clo_id']}-{pair['plo_id']}",
                "job_id": job_id,
                **pair,
                "processed": False,
                "error": None,
                "mapping_scales": [],
                "explanation": None,
            }
            try:
                self.table.put_item(Item=record, ConditionExpression=Attr("pk").not_exists())
            except self.table.meta.client.exceptions.ConditionalCheckFailedException:
                # Another creation attempt already saved this pair; keep its current state.
                continue

    def get(self, job_id: UUID | str) -> dict[str, object] | None:
        """Read a job, return None if missing, or reject it if its retention period has ended."""
        response = self.table.get_item(Key=self._key(job_id), ConsistentRead=True)
        job = response.get("Item")
        if job and self._is_expired(job):
            # Cleanup can run later. Don't let an expired job be read, run or reused until then.
            raise MappingJobExpiredError("Mapping job has expired. Start a new job.")
        return job

    @staticmethod
    def _is_expired(job: dict[str, object]) -> bool:
        return (
            job["status"] in ("completed", "failed")
            and job.get("expires_at") is not None
            and job["expires_at"] <= int(time())
        )

    def cleanup_expired_jobs(self, *, max_jobs: int = 10, pair_limit: int = 100) -> dict[str, int]:
        """Remove a limited number of expired jobs and pairs, outside the API request path."""
        if type(max_jobs) is not int or not 1 <= max_jobs <= 100:
            raise ValueError("Job limit must be an integer between 1 and 100.")
        if type(pair_limit) is not int or not 1 <= pair_limit <= 100:
            raise ValueError("Pair limit must be an integer between 1 and 100.")

        # There is no expiry index. This administrative scan finds job summaries only;
        # it may read the whole table, but each run limits how many jobs and pairs it removes.
        pages = self.table.meta.client.get_paginator("scan").paginate(
            TableName=self.table.name,
            FilterExpression=Attr("pk").begins_with("JOB#") & Attr("sk").eq("METADATA")
            & Attr("status").is_in(["completed", "failed"]) & Attr("expires_at").lte(int(time())),
            ProjectionExpression="job_id",
            ConsistentRead=True,
            PaginationConfig={"PageSize": 100, "MaxItems": max_jobs},
        )
        totals = {"deleted_jobs": 0, "deleted_pairs": 0, "unfinished_jobs": 0}
        for page in pages:
            for item in page["Items"]:
                key = self._key(item["job_id"])
                # Read directly here because normal get() deliberately rejects expired jobs.
                job = self.table.get_item(Key=key, ConsistentRead=True).get("Item")
                if not job or not self._is_expired(job):
                    continue
                deleted_pairs, finished = self._delete_expired_pairs(job, pair_limit)
                totals["deleted_pairs"] += deleted_pairs
                totals["deleted_jobs" if finished else "unfinished_jobs"] += 1
        return totals

    def _delete_expired_pairs(self, job: dict[str, object], limit: int) -> tuple[int, bool]:
        """Delete one page of pairs, keeping the summary until all its pairs are gone."""
        key = self._key(job["job_id"])
        page = self.table.query(
            KeyConditionExpression=Key("pk").eq(key["pk"]) & Key("sk").begins_with("LO_PAIR#"),
            ProjectionExpression="pk, sk",
            ConsistentRead=True,
            Limit=limit,
        )
        condition = (
            Attr("status").is_in(["completed", "failed"])
            & Attr("expires_at").eq(job["expires_at"]) & Attr("input_hash").eq(job["input_hash"])
        )
        expression = ConditionExpressionBuilder().build_expression(condition)
        for pair in page["Items"]:
            # Check the summary and delete the pair together. A stale cleanup must not delete
            # new data if another cleanup finished and the same job ID was later reused.
            self.table.meta.client.transact_write_items(TransactItems=[
                {"ConditionCheck": {
                    "TableName": self.table.name,
                    "Key": key,
                    "ConditionExpression": expression.condition_expression,
                    "ExpressionAttributeNames": expression.attribute_name_placeholders,
                    "ExpressionAttributeValues": expression.attribute_value_placeholders,
                }},
                {"Delete": {"TableName": self.table.name, "Key": pair}},
            ])

        if page.get("LastEvaluatedKey"):
            # The next cleanup starts with the remaining pairs, so no cleanup cursor needs saving.
            return len(page["Items"]), False
        # Delete the summary last. If cleanup fails halfway, it remains available to find next time.
        self.table.delete_item(Key=key, ConditionExpression=condition)
        return len(page["Items"]), True

    def acquire_batch_lock(self, job_id: UUID | str) -> str:
        """Claim an available job lock and return this batch's unique ownership token."""
        lock_token = str(uuid4())
        now = int(time())
        try:
            # DynamoDB checks and writes together, so two requests cannot both claim the lock.
            self.table.update_item(
                Key=self._key(job_id),
                UpdateExpression="SET batch_lock_token = :token, batch_lock_expires_at = :expires",
                ExpressionAttributeValues={":token": lock_token, ":expires": now + BATCH_LOCK_SECONDS},
                ConditionExpression=Attr("pairs_ready").eq(True)
                & Attr("status").is_in(["pending", "in_progress"])
                & (Attr("batch_lock_token").not_exists() | Attr("batch_lock_expires_at").lte(now)),
            )
        except self.table.meta.client.exceptions.ConditionalCheckFailedException:
            raise MappingJobLockError(
                "Mapping job is already processing or no longer available for a batch."
            ) from None
        return lock_token

    def release_batch_lock(self, job_id: UUID | str, lock_token: str) -> bool:
        """Release only this batch's lock; leave a newer batch's lock alone."""
        try:
            self.table.update_item(
                Key=self._key(job_id),
                UpdateExpression="REMOVE batch_lock_token, batch_lock_expires_at",
                ConditionExpression=Attr("batch_lock_token").eq(lock_token),
            )
        except self.table.meta.client.exceptions.ConditionalCheckFailedException:
            return False
        return True

    @staticmethod
    def _batch_lock_condition(lock_token: str | None):
        """Require a live owned lock, or no lock for direct storage calls outside a batch."""
        if lock_token is None:
            return Attr("batch_lock_token").not_exists()
        return Attr("batch_lock_token").eq(lock_token) & Attr("batch_lock_expires_at").gt(int(time()))

    @staticmethod
    def _check_batch_lock(job: dict[str, object], lock_token: str | None) -> None:
        """Explain a lost lock; write conditions still enforce ownership atomically."""
        if lock_token is None and "batch_lock_token" not in job:
            return
        if (
            lock_token is not None
            and job.get("batch_lock_token") == lock_token
            and job.get("batch_lock_expires_at", 0) > int(time())
        ):
            return
        raise MappingJobLockError("Mapping job processing lock is no longer held by this batch.")

    def get_pairs(self, job_id: UUID | str) -> list[dict[str, object]]:
        """Return all pairs for this job, including results once they have been saved."""
        # Query only this job's pair records and let the SDK fetch every page.
        paginator = self.table.meta.client.get_paginator("query")
        pages = paginator.paginate(
            TableName=self.table.name,
            KeyConditionExpression=Key("pk").eq(self._key(job_id)["pk"])
            & Key("sk").begins_with("LO_PAIR#"),
            ConsistentRead=True,
        )
        return [record for page in pages for record in page["Items"]]

    def get_results_page(
        self, job_id: UUID | str, *, limit: int = 50, cursor: str | None = None,
    ) -> dict[str, object]:
        """Read one page of saved results and errors, leaving pending pairs out."""
        if type(limit) is not int or not 1 <= limit <= 100:
            raise ValueError("Results limit must be an integer between 1 and 100.")
        job_key = self._key(job_id)
        query = {
            "KeyConditionExpression": Key("pk").eq(job_key["pk"])
            & Key("sk").begins_with("LO_PAIR#"),
            # Saved errors still have processed=False, but they are outcomes too.
            "FilterExpression": Attr("processed").eq(True) | Attr("error").ne(None),
            "ConsistentRead": True,
            "Limit": limit,
        }
        if cursor is not None:
            # Keep the cursor tied to this job and reject keys outside its pair records.
            try:
                start_key = json.loads(base64.b64decode(cursor, altchars=b"-_", validate=True))
                if (
                    not isinstance(start_key, dict)
                    or set(start_key) != {"pk", "sk"}
                    or start_key["pk"] != job_key["pk"]
                    or not isinstance(start_key["sk"], str)
                    or not re.fullmatch(r"LO_PAIR#[1-9][0-9]*-[1-9][0-9]*", start_key["sk"])
                ):
                    raise ValueError
            except ValueError:
                raise InvalidResultsCursorError("Invalid results cursor for this job.") from None
            query["ExclusiveStartKey"] = start_key

        # Read just one DynamoDB page. The limit is applied before filtering, so even
        # an empty results page can have a cursor that Laravel needs to follow.
        page = self.table.query(**query)
        next_cursor = None
        if page.get("LastEvaluatedKey"):
            next_cursor = base64.urlsafe_b64encode(
                json.dumps(page["LastEvaluatedKey"]).encode("utf-8")
            ).decode("ascii")
        return {"results": page["Items"], "next_cursor": next_cursor}

    def get_pending_pairs(self, job_id: UUID | str, *, limit: int) -> list[dict[str, object]]:
        """Return up to limit pairs without a saved result or error, from a ready job."""
        if type(limit) is not int or limit < 1:
            raise ValueError("Pair limit must be a positive integer.")
        job = self.get(job_id)
        if job is None or not job["pairs_ready"]:
            raise ValueError("Mapping job does not exist or is not ready.")
        if job["status"] not in ("pending", "in_progress"):
            return []

        paginator = self.table.meta.client.get_paginator("query")
        pages = paginator.paginate(
            TableName=self.table.name,
            KeyConditionExpression=Key("pk").eq(job["pk"]) & Key("sk").begins_with("LO_PAIR#"),
            # Failed checks have processed=False too, but should not be retried automatically.
            FilterExpression=Attr("processed").eq(False) & Attr("error").eq(None),
            ConsistentRead=True,
            # Filtering can leave empty pages. Keep looking until we have enough pending pairs.
            PaginationConfig={"PageSize": limit, "MaxItems": limit},
        )
        return [record for page in pages for record in page["Items"]]

    def save_pair_result(
        self,
        job_id: UUID | str,
        clo_id: int,
        plo_id: int,
        *,
        mapping_scale_ids: list[int],
        explanation: str,
        lock_token: str | None = None,
    ) -> bool:
        """Save the chosen level IDs and explanation. An empty list means a valid no-match."""
        if not isinstance(mapping_scale_ids, list) or any(
            type(value) is not int for value in mapping_scale_ids
        ):
            raise ValueError("Mapping scale IDs must be a list of integers.")
        if len(set(mapping_scale_ids)) != len(mapping_scale_ids):
            raise ValueError("Mapping scale IDs must be unique.")
        if not isinstance(explanation, str) or not explanation.strip():
            raise ValueError("Mapping explanation must be nonblank text.")
        return self._save_pair_outcome(job_id, clo_id, plo_id, mapping_scale_ids, explanation, None, lock_token)

    def save_pair_error(
        self, job_id: UUID | str, clo_id: int, plo_id: int, *, error: str, lock_token: str | None = None,
    ) -> bool:
        """Record a failed check separately from a valid no-match result."""
        if not isinstance(error, str) or not error.strip():
            raise ValueError("Mapping error must be nonblank text.")
        return self._save_pair_outcome(job_id, clo_id, plo_id, [], None, error, lock_token)

    def finish_if_complete(self, job_id: UUID | str, *, lock_token: str | None = None) -> dict[str, object]:
        """Finish a job only when every pair has a saved result or error, and return its progress."""
        job = self.get(job_id)
        if job is None or not job["pairs_ready"]:
            raise ValueError("Mapping job does not exist or is not ready.")
        if job["status"] not in ("pending", "in_progress"):
            return job
        self._check_batch_lock(job, lock_token)
        if job["processed_pairs"] + job["errored_pairs"] != job["total_pairs"]:
            return job

        final_status = "completed"
        if job["errored_pairs"]:
            final_status = "failed"
        completed_at = datetime.fromtimestamp(time(), UTC)
        # Keep the job through the next full calendar month. A December finish expires February 1.
        # Use UTC month boundaries, and only set these dates once when the job first finishes.
        expiry_month = completed_at.month + 2
        expires_at = datetime(
            completed_at.year + (expiry_month - 1) // 12,
            (expiry_month - 1) % 12 + 1,
            1,
            tzinfo=UTC,
        )
        try:
            response = self.table.update_item(
                Key=self._key(job_id),
                UpdateExpression="SET #status = :status, completed_at = :completed, expires_at = :expires",
                ExpressionAttributeNames={"#status": "status"},
                ExpressionAttributeValues={
                    ":status": final_status,
                    ":completed": completed_at.isoformat(),
                    ":expires": int(expires_at.timestamp()),
                },
                # Recheck the progress we read before marking the job finished.
                ConditionExpression=Attr("pairs_ready").eq(True)
                & Attr("input_hash").eq(job["input_hash"])
                & Attr("status").is_in(["pending", "in_progress"])
                & Attr("processed_pairs").eq(job["processed_pairs"])
                & Attr("errored_pairs").eq(job["errored_pairs"])
                & self._batch_lock_condition(lock_token),
                ReturnValues="ALL_NEW",
            )
        except self.table.meta.client.exceptions.ConditionalCheckFailedException:
            # Another attempt may have already finished the job.
            current = self.get(job_id)
            if current is None:
                raise
            self._check_batch_lock(current, lock_token)
            return current
        return response["Attributes"]

    def _save_pair_outcome(
        self,
        job_id: UUID | str,
        clo_id: int,
        plo_id: int,
        mapping_scale_ids: list[int],
        explanation: str | None,
        error: str | None,
        lock_token: str | None,
    ) -> bool:
        """Return True when saved, or False if an active job already has this pair's outcome."""
        job = self.get(job_id)
        if job is None or not job["pairs_ready"]:
            raise ValueError("Mapping job does not exist or is not ready.")
        self._check_batch_lock(job, lock_token)
        allowed_ids = {scale["map_scale_id"] for scale in job["mapping_scale_options"]}
        if not set(mapping_scale_ids).issubset(allowed_ids):
            raise ValueError("Mapping scale IDs must belong to the job's original levels.")

        pair_key = {"pk": job["pk"], "sk": f"LO_PAIR#{clo_id}-{plo_id}"}
        # A valid no-match still counts as processed. Failed checks only add to errored_pairs.
        successful = error is None
        # Save the outcome and counts together. A failed write must not leave only one updated.
        # Transaction conditions use strings because Boto3's Attr placeholders are added at the top level.
        # Build the lock condition explicitly for the nested job update. A stale batch
        # cannot save either the pair or its counts after another batch takes ownership.
        lock_condition = ConditionExpressionBuilder().build_expression(self._batch_lock_condition(lock_token))
        try:
            self.table.meta.client.transact_write_items(
                TransactItems=[
                    {
                        "Update": {
                            "TableName": self.table.name,
                            "Key": pair_key,
                            "UpdateExpression": (
                                "SET #processed = :processed, #error = :error, "
                                "mapping_scales = :levels, explanation = :explanation"
                            ),
                            # Only save an existing pair that has neither a result nor an error.
                            "ConditionExpression": "#processed = :pending AND #error = :empty",
                            "ExpressionAttributeNames": {"#processed": "processed", "#error": "error"},
                            "ExpressionAttributeValues": {
                                ":processed": successful,
                                ":error": error,
                                ":levels": mapping_scale_ids,
                                ":explanation": explanation,
                                ":pending": False,
                                ":empty": None,
                            },
                        },
                    },
                    {
                        "Update": {
                            "TableName": self.table.name,
                            "Key": self._key(job_id),
                            # Add to the current counts so overlapping saves cannot lose progress.
                            "UpdateExpression": (
                                "SET #status = :running "
                                "ADD processed_pairs :processed, mapped_pairs :mapped, errored_pairs :errored"
                            ),
                            # Recheck readiness and inputs, and block writes to finished jobs.
                            "ConditionExpression": (
                                "pairs_ready = :ready AND input_hash = :input_hash "
                                f"AND #status IN (:pending, :running) AND {lock_condition.condition_expression}"
                            ),
                            "ExpressionAttributeNames": {
                                "#status": "status", **lock_condition.attribute_name_placeholders,
                            },
                            "ExpressionAttributeValues": {
                                **lock_condition.attribute_value_placeholders,
                                ":processed": int(successful),
                                ":mapped": int(bool(mapping_scale_ids)),
                                ":errored": int(not successful),
                                ":ready": True,
                                ":input_hash": job["input_hash"],
                                ":pending": "pending",
                                ":running": "in_progress",
                            },
                        },
                    },
                ],
            )
        except self.table.meta.client.exceptions.TransactionCanceledException as exc:
            # Cancellation reasons follow the update order above: pair first, job second.
            reasons = [reason.get("Code") for reason in exc.response.get("CancellationReasons", [])]
            if len(reasons) == 2 and reasons[1] == "ConditionalCheckFailed":
                current = self.get(job_id)
                if current is not None:
                    self._check_batch_lock(current, lock_token)
            if reasons == ["ConditionalCheckFailed", "None"]:
                pair = self.table.get_item(Key=pair_key, ConsistentRead=True).get("Item")
                # Keep the first saved outcome, even if a later attempt got a different answer.
                if pair and (pair["processed"] or pair["error"] is not None):
                    return False
            # Missing pairs and other storage failures must still reach the caller.
            raise
        return True
