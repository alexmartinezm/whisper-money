//! Whether an account counts in the net worth.

use laravel::model::update;
use laravel::prelude::*;
use laravel::validation::{ValidRequest, ValidatesRequest};

use super::owns_routed_account;
use crate::http::redirects::back;
use crate::models::Account;

#[laravel::input]
pub struct UpdateNetWorthInclusion {
    #[validate(required, invalid = "The include in net worth field must be true or false.")]
    include_in_net_worth: bool,
}

impl ValidatesRequest for UpdateNetWorthInclusion {
    async fn authorize(request: &Request) -> laravel::Result<bool> {
        owns_routed_account(request).await
    }
}

pub async fn update(mut account: Account, input: ValidRequest<UpdateNetWorthInclusion>) -> laravel::Result<Redirect> {
    let (form, request) = input.into_parts();
    update!(account {
        include_in_net_worth: form.include_in_net_worth
    })
    .await?;

    Ok(back(&request))
}
