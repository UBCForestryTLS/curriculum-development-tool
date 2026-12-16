from fastapi import FastAPI, Request
from fastapi.responses import JSONResponse

from app.job_routes import router as job_router
from app.job_store import MappingJobExpiredError


app = FastAPI(title="Learning Outcome Mapping API")
app.include_router(job_router)


@app.exception_handler(MappingJobExpiredError)
async def expired_job_response(_request: Request, _error: MappingJobExpiredError) -> JSONResponse:
    # Every job route reports expiry the same way. Laravel must start fresh rather than retry this ID.
    return JSONResponse(status_code=410, content={"detail": "Mapping job has expired. Start a new job."})


@app.get("/health")
def health() -> dict[str, str]:
    return {"status": "ok"}
