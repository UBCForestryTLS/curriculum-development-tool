from datetime import datetime
from typing import Annotated, Literal, Self
from uuid import UUID

from pydantic import BaseModel, ConfigDict, Field, StringConstraints, model_validator


PositiveId = Annotated[int, Field(strict=True, gt=0)]
# Reject blank text without changing the text sent to the model.
NonBlankText = Annotated[str, StringConstraints(strict=True, pattern=r"\S")]


class _JobInput(BaseModel):
    model_config = ConfigDict(extra="forbid")


class CourseLearningOutcome(_JobInput):
    l_outcome_id: PositiveId
    l_outcome: NonBlankText


class ProgramLearningOutcome(_JobInput):
    pl_outcome_id: PositiveId
    pl_outcome: NonBlankText


class MappingScaleInput(_JobInput):
    map_scale_id: PositiveId
    title: NonBlankText
    abbreviation: NonBlankText
    description: NonBlankText


class MappingJobRequest(_JobInput):
    """Inputs for a new job. The service supplies status, counts and timestamps."""

    # Laravel supplies this ID so retries can refer to the same job.
    job_id: UUID
    course_id: PositiveId
    program_id: PositiveId
    # Send each outcome once; the service will pair every CLO with every PLO.
    # For example, 2 CLOs and 3 PLOs produce 6 pairs without repeating text in the request.
    course_learning_outcomes: list[CourseLearningOutcome] = Field(min_length=1)
    program_learning_outcomes: list[ProgramLearningOutcome] = Field(min_length=1)
    mapping_scales: list[MappingScaleInput] = Field(min_length=1)

    @model_validator(mode="after")
    def validate_unique_inputs(self) -> Self:
        # Repeated outcome IDs would produce duplicate pair records in the job.
        clo_ids = [clo.l_outcome_id for clo in self.course_learning_outcomes]
        if len(set(clo_ids)) != len(clo_ids):
            raise ValueError("CLO IDs must be unique within a job.")

        plo_ids = [plo.pl_outcome_id for plo in self.program_learning_outcomes]
        if len(set(plo_ids)) != len(plo_ids):
            raise ValueError("PLO IDs must be unique within a job.")

        scale_ids = [scale.map_scale_id for scale in self.mapping_scales]
        if len(set(scale_ids)) != len(scale_ids):
            raise ValueError("Mapping scale IDs must be unique within a job.")

        # Each label returned by the model must identify one mapping level.
        abbreviations = [scale.abbreviation for scale in self.mapping_scales]
        if len(set(abbreviations)) != len(abbreviations):
            raise ValueError("Mapping scale abbreviations must be unique within a job.")

        return self


class MappingRetryPair(_JobInput):
    clo_id: PositiveId
    plo_id: PositiveId


class MappingJobRetryInputs(MappingJobRequest):
    """Laravel's saved inputs and exact failed pairs, used if the AWS source has expired or disappeared."""

    pairs: list[MappingRetryPair] = Field(min_length=1)

    @model_validator(mode="after")
    def validate_retry_pairs(self) -> Self:
        clo_ids = {clo.l_outcome_id for clo in self.course_learning_outcomes}
        plo_ids = {plo.pl_outcome_id for plo in self.program_learning_outcomes}
        pair_ids = {(pair.clo_id, pair.plo_id) for pair in self.pairs}
        if len(pair_ids) != len(self.pairs):
            raise ValueError("Retry pairs must be unique.")
        if any(clo_id not in clo_ids or plo_id not in plo_ids for clo_id, plo_id in pair_ids):
            raise ValueError("Retry pairs must refer to the supplied outcomes.")
        return self


class MappingJobRetryRequest(_JobInput):
    """Retry saved failures, with optional local inputs if the original AWS job is unavailable."""

    job_id: UUID
    fallback_inputs: MappingJobRetryInputs | None = None

    @model_validator(mode="after")
    def validate_fallback_job_id(self) -> Self:
        if self.fallback_inputs is not None and self.fallback_inputs.job_id != self.job_id:
            raise ValueError("Fallback inputs must use the new retry job ID.")
        return self


class MappingJobResponse(BaseModel):
    """Job information returned to Laravel, without DynamoDB keys or the input hash."""

    job_id: UUID
    # Keep retry results linked to their source job. Normal jobs have no source.
    retry_of_job_id: UUID | None = None
    course_id: int
    program_id: int
    total_clos: int
    total_plos: int
    total_pairs: int
    processed_pairs: int
    mapped_pairs: int
    errored_pairs: int
    status: Literal["pending", "in_progress", "failed", "completed"]
    created_at: datetime
    # Active jobs have no expiry. Older records may also lack these fields.
    completed_at: datetime | None = None
    expires_at: int | None = None
    pairs_ready: bool


class MappingPairResult(BaseModel):
    """A saved pair outcome, without internal keys or the original outcome text."""

    clo_id: int
    plo_id: int
    # A saved error has processed=False; a successful no-match has True and no levels.
    processed: bool
    mapping_scales: list[int]
    explanation: str | None
    error: str | None


class MappingJobResultsResponse(MappingJobResponse):
    """Saved outcomes for one page, alongside the job's progress when it was read."""

    results: list[MappingPairResult]
    # None ends this read, not necessarily the job. Check status separately.
    next_cursor: str | None
