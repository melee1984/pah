<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

use App\Support\CustomerRegistrationRules;
use App\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;


class RegisterController extends Controller
{	

   public function store(Request $request) 
   	{	
	    $validated = $request->validate([
			'firstname' => CustomerRegistrationRules::name(),
			'lastname' => CustomerRegistrationRules::name(),
	        'email' => CustomerRegistrationRules::email(),
	        'mobile' => CustomerRegistrationRules::mobile(),
	        'password' => CustomerRegistrationRules::password(),
	    ], CustomerRegistrationRules::messages());

	    $input = CustomerRegistrationRules::normalized($validated);

	    $user = User::create([
	    	'firstname' => $input['firstname'],
	    	'lastname' => $input['lastname'],
	    	'email' => $input['email'],
	    	'mobile' => $input['mobile'],
	    	'password' => Hash::make($validated['password']),
	    	'api_token' => Str::random(80),
			'ip_address' => \Request::ip()
		]);

	   if ($user) {
			
			$user->sendEmailVerificationNotification();
						
			$data['message'] = "We have sent you the email verification to your registered email address. Please check and confirm your registration. Thank you.";
			$data['type'] = "success";
			$data['title'] = "Great!";
			$data['status'] = 1;
		}
		else {
			$data['message'] = "We've encounter some issue during process. Please refresh your page and try again. Thank you.";
			$data['type'] = "error";
			$data['title'] = "Sorry!";
			$data['status'] = 0;	
		}
		
		// $status = Mail::to($contactus->email)
		// 				->send(new ContactUsMail($contactus));	
	
		return response()->json($data, 200);
   	}
   	
}
