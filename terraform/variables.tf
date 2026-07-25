variable "aws_region" {
  description = "AWS region for GrocerEase infrastructure"
  type        = string
  default     = "us-east-1"
}

variable "environment" {
  description = "Deployment environment (production, staging, dev)"
  type        = string
  default     = "production"
}

variable "vpc_cidr" {
  description = "CIDR block for Virtual Private Cloud (VPC)"
  type        = string
  default     = "10.0.0.0/16"
}

variable "instance_type" {
  description = "EC2 instance size for application node"
  type        = string
  default     = "t3.medium"
}

variable "db_instance_class" {
  description = "RDS PostgreSQL DB instance type"
  type        = string
  default     = "db.t4g.micro"
}

variable "db_name" {
  description = "Database name"
  type        = string
  default     = "grocerease_prod"
}

variable "db_username" {
  description = "Database master username"
  type        = string
  default     = "grocerease_admin"
}

variable "db_password" {
  description = "Database master password"
  type        = string
  sensitive   = true
}

variable "ssh_public_key" {
  description = "SSH public key content for EC2 instance access"
  type        = string
}
