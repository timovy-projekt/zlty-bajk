export default function rentalApplications(endpoint) {
    let requestNumber = 0;

    return {
        status: "submitted",
        perPage: 10,
        applications: [],
        meta: null,
        loading: false,
        error: "",
        reviewingId: null,
        reviewError: "",
        reviewMessage: "",
        cancellingId: null,
        cancelError: "",
        cancelMessage: "",

        init() {
            this.load();
        },

        async load(page = 1) {
            const currentRequest = ++requestNumber;
            const url = new URL(endpoint);
            url.searchParams.set("per_page", this.perPage);
            url.searchParams.set("page", page);

            if (this.status) {
                url.searchParams.set("status", this.status);
            }

            this.loading = true;
            this.error = "";
            this.applications = [];
            this.meta = null;

            try {
                const response = await fetch(url, {
                    headers: { Accept: "application/json" },
                    credentials: "same-origin",
                });

                if (!response.ok) {
                    throw new Error(
                        response.status === 401 || response.status === 403
                            ? "Nemáte oprávnenie zobraziť žiadosti alebo vaše prihlásenie vypršalo."
                            : "Žiadosti sa nepodarilo načítať. Skúste to znova.",
                    );
                }

                const result = await response.json();

                if (
                    !Array.isArray(result.data) ||
                    !result.meta ||
                    !Number.isInteger(result.meta.total) ||
                    !Number.isInteger(result.meta.current_page) ||
                    !Number.isInteger(result.meta.last_page)
                ) {
                    throw new Error(
                        "Server vrátil neplatné údaje o žiadostiach.",
                    );
                }

                if (currentRequest === requestNumber) {
                    this.applications = result.data;
                    this.meta = result.meta;
                }
            } catch (error) {
                if (currentRequest === requestNumber) {
                    this.error =
                        error instanceof Error &&
                        !(error instanceof TypeError) &&
                        !(error instanceof SyntaxError) &&
                        error.message
                            ? error.message
                            : "Žiadosti sa nepodarilo načítať. Skúste to znova.";
                }
            } finally {
                if (currentRequest === requestNumber) {
                    this.loading = false;
                }
            }
        },

        async reject(application, csrfToken) {
            return this.review(application, csrfToken, 'reject');
        },

        async approve(application, csrfToken) {
            return this.review(application, csrfToken, 'approve');
        },

        async review(application, csrfToken, action) {
            const decisions = {
                approve: { status: 'approved', message: 'schválená', verb: 'schváliť' },
                reject: { status: 'rejected', message: 'zamietnutá', verb: 'zamietnuť' },
            };

            if (!Object.hasOwn(decisions, action) || this.reviewingId !== null || !application.actions?.[action]) {
                return;
            }

            const decision = decisions[action];
            const failureMessage = `Žiadosť sa nepodarilo ${decision.verb}. Skúste to znova.`;
            this.reviewingId = application.id;
            this.reviewError = "";
            this.reviewMessage = "";

            try {
                const result = await fetch(application.actions[action], {
                    method: "PATCH",
                    headers: {
                        Accept: "application/json",
                        "Content-Type": "application/json",
                        "X-CSRF-TOKEN": csrfToken,
                    },
                    credentials: "same-origin",
                    body: JSON.stringify({}),
                });

                if (!result.ok) {
                    if (result.status === 401 || result.status === 403) {
                        this.reviewError =
                            "Nemáte oprávnenie posúdiť žiadosť alebo vaše prihlásenie vypršalo.";
                    } else if (result.status === 419) {
                        this.reviewError =
                            "Platnosť formulára vypršala. Obnovte stránku a skúste to znova.";
                    } else if (result.status === 409) {
                        const conflict = await result.json();
                        this.reviewError =
                            conflict.message ||
                            "Žiadosť už bola posúdená. Obnovte zoznam žiadostí.";
                        await this.refreshCurrentPage();
                    } else {
                        this.reviewError = failureMessage;
                    }

                    return;
                }

                const payload = await result.json();

                if (
                    payload.data?.id !== application.id ||
                    payload.data.status !== decision.status ||
                    (action === 'approve' && (!Number.isInteger(payload.data.rental?.id)
                        || payload.data.rental.status !== 'reserved' || !Number.isInteger(payload.data.rental.bike?.id)))
                ) {
                    throw new Error("Invalid review response");
                }

                this.reviewMessage = `Žiadosť č. ${application.id} bola ${decision.message}.`;
                await this.refreshCurrentPage();
            } catch {
                this.reviewError = failureMessage;
            } finally {
                this.reviewingId = null;
            }
        },

        async cancel(application, csrfToken) {
            if (this.cancellingId !== null || !application.actions?.cancel) {
                return;
            }

            if (
                !confirm(`Naozaj chcete zrušiť žiadosť č. ${application.id}?`)
            ) {
                return;
            }

            this.cancellingId = application.id;
            this.cancelError = "";
            this.cancelMessage = "";

            try {
                const result = await fetch(application.actions.cancel, {
                    method: "PATCH",
                    headers: {
                        Accept: "application/json",
                        "Content-Type": "application/json",
                        "X-CSRF-TOKEN": csrfToken,
                    },
                    credentials: "same-origin",
                    body: JSON.stringify({}),
                });

                if (!result.ok) {
                    if (result.status === 401 || result.status === 403) {
                        this.cancelError =
                            "Túto žiadosť nemôžete zrušiť alebo vaše prihlásenie vypršalo.";
                    } else if (result.status === 419) {
                        this.cancelError =
                            "Platnosť formulára vypršala. Obnovte stránku a skúste to znova.";
                    } else if (result.status === 409 || result.status === 422) {
                        const conflict = await result.json().catch(() => ({}));
                        this.cancelError =
                            conflict.message ||
                            "Žiadosť už nie je možné zrušiť. Obnovte zoznam žiadostí.";
                        await this.refreshCurrentPage();
                    } else {
                        this.cancelError =
                            "Žiadosť sa nepodarilo zrušiť. Skúste to znova.";
                    }

                    return;
                }

                this.cancelMessage = `Žiadosť č. ${application.id} bola zrušená.`;
                await this.refreshCurrentPage();
            } catch {
                this.cancelError =
                    "Žiadosť sa nepodarilo zrušiť. Skúste to znova.";
            } finally {
                this.cancellingId = null;
            }
        },

        async refreshCurrentPage() {
            await this.load(this.currentPage);

            if (this.meta && this.currentPage > this.lastPage) {
                await this.load(this.lastPage);
            }
        },

        resetFilters() {
            this.status = "";
            this.perPage = 20;

            return this.load(1);
        },

        get currentPage() {
            return this.meta?.current_page ?? 1;
        },

        get lastPage() {
            return this.meta?.last_page ?? 1;
        },

        get total() {
            return this.meta?.total ?? 0;
        },

        statusLabel(status) {
            return (
                {
                    submitted: "Nová",
                    approved: "Schválená",
                    rejected: "Zamietnutá",
                    cancelled: "Zrušená",
                }[status] ?? status
            );
        },

        formatDate(value, withTime = true) {
            if (!value) {
                return "Neuvedené";
            }

            const dateOnly = typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value);
            const date = new Date(value);

            return Number.isNaN(date.getTime())
                ? "Neplatný dátum"
                : new Intl.DateTimeFormat("sk-SK", {
                      dateStyle: "medium",
                      timeStyle: withTime && !dateOnly ? "short" : undefined,
                      timeZone: dateOnly ? 'UTC' : undefined,
                  }).format(date);
        },

        requestedTermLabel(application) {
            if (!application.start_date && !application.end_date) {
                return 'Neuvedené';
            }

            return `${this.formatDate(application.start_date, false)} – ${this.formatDate(application.end_date, false)}`;
        },

        requestedBikeTypeLabel(application) {
            if (!application.bike_type) {
                return 'Neuvedené';
            }

            const labels = {
                standard: 'Štandardný',
                junior: 'Juniorský',
                senior: 'Seniorský',
            };

            return Object.hasOwn(labels, application.bike_type) ? labels[application.bike_type] : 'Neznámy typ';
        },

        bikeLabel(application) {
            const bike = application.rental?.bike;

            if (!bike) {
                return "—";
            }

            return bike.model
                ? `${bike.inventory_number} (${bike.model})`
                : bike.inventory_number;
        },

        termLabel(application) {
            const rental = application.rental;

            if (!rental?.starts_at) {
                return "—";
            }

            return `${this.formatDate(rental.starts_at, false)} – ${this.formatDate(rental.ends_at, false)}`;
        },

        paymentLabel(application) {
            const paymentRequests = application.rental?.payment_requests ?? [];

            if (paymentRequests.length === 0) {
                return "—";
            }

            const types = {
                rental_fee: "Nájomné",
                deposit: "Zábezpeka",
                damage_fee: "Náhrada škody",
                other: "Iná úhrada",
            };

            return paymentRequests
                .map((paymentRequest) => {
                    const currency = paymentRequest.currency ?? "EUR";
                    let state = paymentRequest.paid ? "Uhradené" : "Neuhradené";

                    if (paymentRequest.status === "cancelled") {
                        state = "Zrušený predpis";
                    } else if (
                        !paymentRequest.paid &&
                        Number(paymentRequest.paid_amount) > 0
                    ) {
                        state = `Čiastočne uhradené (${paymentRequest.paid_amount} ${currency})`;
                    }

                    return `${types[paymentRequest.type] ?? "Úhrada"}: ${paymentRequest.amount} ${currency} · ${state}`;
                })
                .join("; ");
        },

        paymentReferenceLabel(application) {
            const paymentRequests = application.rental?.payment_requests ?? [];

            return (
                paymentRequests
                    .filter(
                        (paymentRequest) =>
                            paymentRequest.status !== "cancelled",
                    )
                    .map((paymentRequest) => paymentRequest.payment_reference)
                    .filter(Boolean)
                    .join(", ") || "—"
            );
        },

        customerLabel(application) {
            const customer = application.customer;

            if (!customer) {
                return "—";
            }

            return `${customer.first_name} ${customer.last_name}`.trim();
        },
    };
}
